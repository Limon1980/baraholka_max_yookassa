<?php
/**
 * list_post.php — Автономный CLI-скрипт публикации объявлений из очереди по Cron (каждые 15 минут)
 * 
 * Логика:
 * 1. Проверяет и устанавливает lock-файл (защита от наложения процессов).
 * 2. Извлекает следующее объявление из очереди FIFO (таблица list_message).
 * 3. Публикует пост с медиавложениями в целевой канал MAX (MAX_CHANNEL_CHAT_ID).
 * 4. Обновляет статус объявления в base_baraholka (moder=1, post=1, published_at).
 * 5. Удаляет пост из очереди list_message.
 * 6. Отправляет уведомление автору объявления.
 * 7. В чате администратора на месте редактирует карточку объявления (статус, дата, ссылка на канал).
 * 8. Уведомляет администратора о факте публикации.
 */

// 1. Инициализация и блокировка
if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/config.php')
        ? __DIR__ . '/config.php'
        : __DIR__ . '/config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/classes/MaxApiClient.php';
require_once __DIR__ . '/classes/Db.php';
require_once __DIR__ . '/func.lib.php';
require_once __DIR__ . '/keyboard.php';

$primaryLockDir = __DIR__ . '/locks/';
$lockDir = resolveCronLockDir($primaryLockDir, __DIR__);
if ($lockDir === null) {
    $errMsg = "[CRON_ERROR] Не удалось подготовить директорию для lock-файла (проверьте права на {$primaryLockDir} и системный temp).";
    maxLog($errMsg, 'cron.log');
    fwrite(STDERR, $errMsg . "\n");
    exit(1);
}
$lockFile = $lockDir . 'cron_queue.lock';

// Проверка lock-файла (защита от наложения процессов)
if (file_exists($lockFile)) {
    $mtime = @filemtime($lockFile);
    // Если lock-файл старше 10 минут (600 сек) — аварийное снятие зависшего лока
    if ($mtime !== false && (time() - $mtime > 600)) {
        @unlink($lockFile);
    } else {
        exit("Cron locked: another process is running.\n");
    }
}
if (!@touch($lockFile)) {
    $errMsg = "[CRON_ERROR] Не удалось создать lock-файл: {$lockFile}. Проверьте права доступа.";
    maxLog($errMsg, 'cron.log');
    fwrite(STDERR, $errMsg . "\n");
    exit(1);
}

try {
    $db = Db::getInstance();
    $maxClient = new MaxApiClient();

    // 2. Получение верхнего объявления из очереди (FIFO)
    $postId = $db->getNextQueuePost();
    if (!$postId) {
        @unlink($lockFile);
        exit("Queue is empty.\n");
    }

    $adInfo = $db->getAdInfo($postId);
    if (!$adInfo || (int)$adInfo['moder'] === 2 || (int)$adInfo['post'] === 1) {
        $db->removeFromQueue($postId);
        @unlink($lockFile);
        exit("Invalid post {$postId} removed from queue.\n");
    }

    // 3. Сбор медиавложений
    $photos = $db->getAdPhotos($postId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => ['token' => $p['photo_id']],
        ];
    }

    // 4. Публикация в целевой канал MAX
    $channelChatId = (string)MAX_CHANNEL_CHAT_ID;
    $postText = formatChannelPost($adInfo);
    $sendRes = $maxClient->sendToChat($channelChatId, $postText, [], $photoAttachments);

    if (empty($sendRes['ok'])) {
        maxLog("[CRON_ERROR] Ошибка публикации поста #{$postId}: " . ($sendRes['error'] ?? 'unknown'), 'cron.log');
        @unlink($lockFile);
        exit("Failed to post.\n");
    }

    $channelMid = $sendRes['data']['message']['body']['mid'] ?? null;
    $publishedAt = date('Y-m-d H:i:s');

    // 5. Обновление статусов в БД
    $db->setAdModeration($postId, 1, 1, $publishedAt);
    if ($channelMid) {
        $db->saveChannelMessageId($postId, $channelMid);
    }
    $db->removeFromQueue($postId);

    // 6. Уведомление автору (не отправляем для постов из парсера)
    $authorChatId = (string)($adInfo['chat_id'] ?? '');
    if (($adInfo['source_type'] ?? 'bot') !== 'parser' && $authorChatId !== 'parser' && $authorChatId !== '') {
        $authorMsg = "🎉 <b>Ваше объявление #{$postId} опубликовано в канале барахолки!</b>";
        notifyAuthorAdPublished($maxClient, $db, $authorChatId, $authorMsg);
    }

    // 7. Редактирование карточки в чате администратора
    $adminMid = $db->getAdminCardMessageId($postId);
    if ($adminMid) {
        $adInfo['published_at'] = $publishedAt;
        $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'published', null, $publishedAt);
        $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
        $kb = !empty($channelName) ? [
            [['type' => 'link', 'text' => '📢 Посмотреть в канале', 'url' => "https://max.ru/{$channelName}"]]
        ] : [];
        $maxClient->editMessage($adminMid, $editedAdminText, $kb, $photoAttachments);
    }

    // 8. Уведомление администратору о факте публикации
    $adminUserId = (string)MAX_ADMIN_USER_ID;
    if (!empty($adminUserId) && $adminUserId !== '0') {
        $maxClient->sendMessage($adminUserId, "📢 <b>Опубликовано из очереди:</b> объявление #{$postId}");
    }

    maxLog("[CRON_SUCCESS] Пост #{$postId} успешно опубликован в канал из очереди.", 'cron.log');
    echo "Post #{$postId} published successfully.\n";
} catch (Throwable $e) {
    maxLog("[CRON_EXCEPTION] " . $e->getMessage(), 'cron.log');
    echo "Cron exception: " . $e->getMessage() . "\n";
} finally {
    @unlink($lockFile);
}
