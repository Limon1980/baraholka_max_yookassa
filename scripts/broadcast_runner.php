<?php
/**
 * scripts/broadcast_runner.php — Асинхронный фоновый CLI-раннер массовой рассылки
 *
 * Запуск: php scripts/broadcast_runner.php <broadcast_id>
 *
 * Особенности:
 * 1. Безопасный троттлинг: usleep(50000) (50 мс, ~18–20 RPS, лимит API MAX — 30 RPS).
 * 2. Проверка отмены: каждые 15 сообщений опрашивается БД на статус 'cancelled'.
 * 3. Деактивация недоступных пользователей: если бот заблокирован или чат недоступен, ставится is_active = 0.
 * 4. Итоговый отчет: отправляется администратору MAX_ADMIN_USER_ID по завершении.
 */

// Увеличиваем лимиты времени выполнения для больших рассылок
set_time_limit(0);
ignore_user_abort(true);

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../func.lib.php';

$broadcastId = isset($argv[1]) ? (int)$argv[1] : 0;
if ($broadcastId <= 0) {
    echo "❌ Ошибка: не указан корректный ID рассылки. Использование: php scripts/broadcast_runner.php <id>\n";
    exit(1);
}

$db = Db::getInstance();
if (!$db->isConnected()) {
    echo "❌ Ошибка подключения к базе данных.\n";
    exit(1);
}

$maxClient = new MaxApiClient();

$broadcast = $db->getBroadcastData($broadcastId);
if (!$broadcast) {
    echo "❌ Рассылка #{$broadcastId} не найдена в базе данных.\n";
    exit(1);
}

if ($broadcast['status'] === 'cancelled') {
    echo "ℹ️ Рассылка #{$broadcastId} уже отменена.\n";
    exit(0);
}

// Получаем список активных пользователей для рассылки
$users = $db->getActiveUsers();

// === ТЕСТОВЫЙ СПИСОК ПОЛЬЗОВАТЕЛЕЙ (для выборочной проверки) ===
// Раскомментируйте строки ниже для отправки только на свои тестовые аккаунты:
/*
$users = [
    ['chat_id' => 100000001, 'name' => 'Admin Test'],
    ['chat_id' => 100000002, 'name' => 'User Test'],
];
*/

$totalCount = count($users);

if ($totalCount === 0) {
    $db->updateBroadcastResult($broadcastId, 0, 0, 'No active recipients found', 'completed');
    echo "⚠️ Нет активных пользователей для рассылки #{$broadcastId}.\n";
    exit(0);
}

// Фиксируем статус running и общее число адресатов
$db->updateBroadcastStatus($broadcastId, 'running', $totalCount);

// Формируем медиавложения в формате MAX API
$attachments = [];
$mediaType = $broadcast['media_type'] ?? 'none';
$mediaToken = $broadcast['media_token'] ?? '';

if ($mediaType === 'image' && !empty($mediaToken)) {
    $attachments[] = [
        'type'    => 'image',
        'payload' => ['token' => $mediaToken],
    ];
} elseif ($mediaType === 'video' && !empty($mediaToken)) {
    $attachments[] = [
        'type'    => 'video',
        'payload' => ['token' => $mediaToken],
    ];
}

$messageText = $broadcast['message'];
$startTime = microtime(true);
$successCount = 0;
$failCount = 0;
$isCancelled = false;

maxLog(sprintf("[BROADCAST_START] id=%d, total=%d, media=%s", $broadcastId, $totalCount, $mediaType), 'broadcast.log');

// Основной цикл отправки сообщений
foreach ($users as $index => $user) {
    // Каждые 15 сообщений проверяем, не отменил ли админ рассылку
    if ($index > 0 && $index % 15 === 0) {
        if ($db->isBroadcastCancelled($broadcastId)) {
            $isCancelled = true;
            maxLog(sprintf("[BROADCAST_CANCELLED] id=%d на шаге %d/%d", $broadcastId, $index, $totalCount), 'broadcast.log');
            break;
        }
    }

    $chatId = $user['chat_id'];
    $sendResult = $maxClient->sendMessage((string)$chatId, $messageText, [], $attachments, 'html');

    if (!empty($sendResult['ok'])) {
        $successCount++;
    } else {
        $failCount++;
        $httpCode = $sendResult['code'] ?? 0;
        $errMsg   = (string)($sendResult['error'] ?? '');

        // Если пользователь заблокировал бота или чат недоступен (400, 403, 404 или текстовые маркеры)
        if (
            $httpCode === 400 || 
            $httpCode === 403 || 
            $httpCode === 404 || 
            stripos($errMsg, 'block') !== false || 
            stripos($errMsg, 'not found') !== false || 
            stripos($errMsg, 'forbidden') !== false
        ) {
            $db->deactivateUser($chatId);
            maxLog(sprintf("[USER_DEACTIVATED] chatId=%s, code=%d, err=%s", $chatId, $httpCode, $errMsg), 'broadcast.log');
        }
    }

    // Троттлинг 50 мс (~18–20 сообщений/сек) для соблюдения лимита MAX API 30 RPS
    usleep(50000);
}

// Финализация
$durationSec = max(1, (int)round(microtime(true) - $startTime));
$finalStatus = $isCancelled ? 'cancelled' : 'completed';
$errSummary  = $isCancelled ? 'Отменена администратором' : ($failCount > 0 ? "Ошибок доставки: {$failCount}" : null);

$db->updateBroadcastResult($broadcastId, $successCount, $failCount, $errSummary, $finalStatus);

maxLog(
    sprintf(
        "[BROADCAST_END] id=%d, status=%s, duration=%ds, total=%d, success=%d, fail=%d",
        $broadcastId,
        $finalStatus,
        $durationSec,
        $totalCount,
        $successCount,
        $failCount
    ),
    'broadcast.log'
);

// Отправка итогового отчета администратору бота
$adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
if (!empty($adminUserId)) {
    $statusEmoji = $isCancelled ? '⏹' : '📬';
    $statusTitle = $isCancelled ? '<b>Остановлена администратором</b>' : '<b>Завершена успешно</b>';

    $report = "{$statusEmoji} <b>Отчет о массовой рассылке #{$broadcastId}</b>\n\n"
        . "📊 <b>Статус:</b> {$statusTitle}\n"
        . "⏱ <b>Время:</b> {$durationSec} сек.\n"
        . "👥 <b>Всего адресатов:</b> {$totalCount}\n"
        . "✅ <b>Доставлено:</b> {$successCount}\n"
        . "❌ <b>Ошибок:</b> {$failCount}";

    $maxClient->sendMessage($adminUserId, $report);
}

echo "✅ Рассылка #{$broadcastId} завершена со статусом: {$finalStatus}. Успешно: {$successCount}, ошибок: {$failCount}.\n";
