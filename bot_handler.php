<?php
/**
 * bot_handler.php — Единый обработчик входящих событий мессенджера MAX
 * 
 * Поддерживает работу через Webhook (webhook.php) и Long Polling (bot_longpoll.php).
 * Реализует пошаговый мастер подачи объявлений (FSM), загрузку медиа через токены MAX,
 * валидацию контактов, модерацию администратором и публикацию в канал.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/config.php')
        ? __DIR__ . '/config.php'
        : __DIR__ . '/config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/classes/MaxApiClient.php';
require_once __DIR__ . '/classes/Db.php';
require_once __DIR__ . '/classes/CommentModerator.php';
require_once __DIR__ . '/classes/YooKassaMcpClient.php';
require_once __DIR__ . '/classes/PinnedPostService.php';
require_once __DIR__ . '/keyboard.php';
require_once __DIR__ . '/func.lib.php';

/**
 * Публикация объявления в канале MAX администратором
 */
function adminPublishAd(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    if ((int)$adInfo['post'] === 1) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} уже опубликовано.");
        }
        return;
    }

    $actionDate = date('Y-m-d H:i:s');
    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }

    // Публикация в целевой канал MAX
    $channelChatId = defined('MAX_CHANNEL_CHAT_ID') ? (string)MAX_CHANNEL_CHAT_ID : '';
    $channelText = formatChannelPost($adInfo);
    if (!empty($channelChatId) && $channelChatId !== '0') {
        $postRes = $maxClient->sendToChat($channelChatId, $channelText, [], $photoAttachments);
        if (!empty($postRes['data']['message']['body']['mid'])) {
            $db->saveChannelMessageId($adId, $postRes['data']['message']['body']['mid']);
        }
    } else {
        maxLog("[WARNING] MAX_CHANNEL_CHAT_ID не настроен. Пост не отправлен в канал.", 'errors.log');
    }

    // Обновляем статус модерации и удаляем из очереди
    $db->setAdModeration($adId, 1, 1, $actionDate);
    $db->removeFromQueue($adId);

    // Уведомление автору
    $authorChatId = $adInfo['chat_id'];
    $authorSuccessMsg = "🎉 <b>Ваше объявление #{$adId} успешно опубликовано в канале!</b>\n\nСпасибо, что пользуетесь нашей барахолкой!";
    $maxClient->sendMessage((string)$authorChatId, $authorSuccessMsg, getMaxStartKeyboard());

    // Обновление карточки админа
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'published', null, $actionDate);
    $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
    $finishKb = getMaxAdminFinishedCardKeyboard($channelName);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedAdminText, $finishKb, $photoAttachments);
    }

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Объявление #{$adId} опубликовано в канале!");
    } else {
        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        if (!empty($adminUserId)) {
            $maxClient->sendMessage($adminUserId, "🚀 <b>Объявление #{$adId} опубликовано в канале!</b>");
        }
    }
}

/**
 * Публикация и закрепление объявления в топе канала MAX администратором
 */
function adminPublishAndPinAd(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    if ((int)$adInfo['post'] === 1 && ($adInfo['pin_status'] ?? '') === 'active') {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} уже опубликовано и закреплено.");
        }
        return;
    }

    $hours = (int)($adInfo['pin_duration_hours'] ?? 6);
    if ($hours <= 0) {
        $hours = 6;
    }

    $actionDate = date('Y-m-d H:i:s');
    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }

    // 1. Публикация поста в канал MAX
    $channelChatId = defined('MAX_CHANNEL_CHAT_ID') ? (string)MAX_CHANNEL_CHAT_ID : '';
    $channelText = formatChannelPost($adInfo);
    $publishedMid = null;

    if (!empty($channelChatId) && $channelChatId !== '0') {
        $postRes = $maxClient->sendToChat($channelChatId, $channelText, [], $photoAttachments);
        if (!empty($postRes['data']['message']['body']['mid'])) {
            $publishedMid = $postRes['data']['message']['body']['mid'];
            $db->saveChannelMessageId($adId, $publishedMid);
        }

        // 2. Закрепление сообщения в топе канала (PUT /chats/{chatId}/pin)
        if (!empty($publishedMid)) {
            $pinRes = $maxClient->pinMessage($channelChatId, $publishedMid);
            maxLog("[PIN] adId={$adId}, mid={$publishedMid}, result=" . json_encode($pinRes, JSON_UNESCAPED_UNICODE), 'pins.log');
        }
    } else {
        maxLog("[WARNING] MAX_CHANNEL_CHAT_ID не настроен. Пост не отправлен в канал.", 'errors.log');
    }

    // 3. Активация закрепа в БД (pin_status = 'active', pin_until = NOW() + N часов)
    $db->activatePin($adId, $publishedMid ?: '', $hours);
    $db->removeFromQueue($adId);

    $updatedAd = $db->getAdInfo($adId) ?: $adInfo;
    $pinUntilStr = $updatedAd['pin_until'] ?? "+{$hours} ч";

    // 4. Уведомление автору объявления
    $authorChatId = $adInfo['chat_id'];
    $authorSuccessMsg = "🎉 <b>Ваше объявление #{$adId} успешно опубликовано и закреплено в топе канала на {$hours} ч!</b>\n\n"
        . "🌟 Закреп действует до: <b>{$pinUntilStr}</b>.\n"
        . "Спасибо за использование платного закрепления!";
    $maxClient->sendMessage((string)$authorChatId, $authorSuccessMsg, getMaxStartKeyboard());

    // 5. Обновление карточки модерации администратора
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedAdminText = formatAdminCardPost($updatedAd, count($photos), 'pinned', null, $actionDate);
    $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
    $finishKb = function_exists('getMaxAdminPinnedCardKeyboard')
        ? getMaxAdminPinnedCardKeyboard($channelName)
        : getMaxAdminFinishedCardKeyboard($channelName);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedAdminText, $finishKb, $photoAttachments);
    }

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Объявление #{$adId} опубликовано и закреплено на {$hours} ч!");
    } else {
        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        if (!empty($adminUserId)) {
            $maxClient->sendMessage($adminUserId, "📌 <b>Объявление #{$adId} опубликовано и закреплено на {$hours} ч!</b>");
        }
    }
}

/**
 * Добавление объявления в очередь публикаций администратором
 */
function adminAddToQueue(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    if ((int)$adInfo['post'] === 1) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} уже опубликовано.");
        }
        return;
    }

    $db->setAdModeration($adId, 1, 0);
    $db->addToQueue($adId);
    $queuePos = $db->getQueuePosition($adId);

    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }

    // Редактирование карточки админа на статус "queue"
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'queue', $queuePos);
    $queueKb = getMaxAdminQueueCardKeyboard($adId);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedAdminText, $queueKb, $photoAttachments);
    }

    // Уведомление автору
    $authorChatId = $adInfo['chat_id'];
    $authorMsg = "📥 <b>Ваше объявление #{$adId} добавлено в очередь на публикацию.</b>";
    $maxClient->sendMessage((string)$authorChatId, $authorMsg);

    // Toast или сообщение админу
    $posStr = $queuePos ? " (позиция: {$queuePos})" : "";
    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Добавлено в очередь{$posStr}");
    } else {
        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        if (!empty($adminUserId)) {
            $maxClient->sendMessage($adminUserId, "📥 <b>Объявление #{$adId} добавлено в очередь</b>{$posStr}");
        }
    }
}

/**
 * Удаление объявления из очереди публикаций администратором
 */
function adminDeleteFromQueue(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    $db->removeFromQueue($adId);

    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }

    // Возврат карточки админа в статус "moderation"
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'moderation');
    $hasAiError = (($adInfo['ai_verdict'] ?? '') === 'error');
    $payStatus = (int)($adInfo['pay_status'] ?? 0);
    $modKb = getMaxAdminCardKeyboard($adId, $adInfo['chat_id'] ?? '', $hasAiError, $payStatus);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedAdminText, $modKb, $photoAttachments);
    }

    // Уведомление автору
    $authorChatId = $adInfo['chat_id'];
    $authorMsg = "Ваше объявление #{$adId} убрано из очереди модератором.";
    $maxClient->sendMessage((string)$authorChatId, $authorMsg);

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Удалено из очереди");
    } else {
        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        if (!empty($adminUserId)) {
            $maxClient->sendMessage($adminUserId, "❌ <b>Объявление #{$adId} убрано из очереди</b>");
        }
    }
}

/**
 * Отправка счета на оплату коммерческого объявления администратором (СБП 50 ₽)
 */
function adminRequestCommercialPayment(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.", true);
        }
        return;
    }

    if ((int)$adInfo['post'] === 1) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} уже опубликовано.", true);
        }
        return;
    }

    if ((int)($adInfo['pay_status'] ?? 0) === 1) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} уже оплачено.", true);
        }
        return;
    }

    $authorChatId = (string)($adInfo['chat_id'] ?? '');
    if (empty($authorChatId)) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Ошибка: не найден ID автора объявления.", true);
        }
        return;
    }

    require_once __DIR__ . '/classes/YooKassaClient.php';
    $yooClient = new YooKassaClient();
    $price = defined('AD_COMMERCIAL_PRICE') ? (float)AD_COMMERCIAL_PRICE : 50.00;
    $priceInt = (int)$price;
    $description = "Публикация коммерческого объявления #{$adId}";

    $payment = $yooClient->createPayment($adId, $authorChatId, $price, $description);

    if (!$payment || empty($payment['confirmation_url'])) {
        $lastErr = $yooClient->getLastError();
        maxLog("[YOOKASSA ERROR] Не удалось создать платеж для #{$adId}: {$lastErr}", 'yookassa.log');
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Ошибка ЮKassa: " . ($lastErr ?: 'сбой запроса'), true);
        }
        return;
    }

    // Сохранение платежа и статуса ожидания оплаты
    $db->saveYookassaPayment($adId, $payment['payment_id'], $payment['confirmation_url']);
    $db->setAdPaymentStatus($adId, 0, 'commercial_pending');

    // Уведомление автору объявления с кнопкой оплаты через СБП
    $authorMsg = "💼 <b>Ваше объявление #{$adId} определено как коммерческое.</b>\n\n"
        . "Согласно правилам барахолки, коммерческие объявления публикуются на платной основе.\n"
        . "💰 <b>Стоимость публикации:</b> {$priceInt} ₽ (оплата через СБП без лишних комиссий).\n\n"
        . "Для размещения объявления нажмите кнопку ниже и завершите оплату через СБП:";

    $maxClient->sendMessage($authorChatId, $authorMsg, getMaxPaymentKeyboard($payment['confirmation_url'], $adId));

    // Toast администратору
    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Ссылка на оплату {$priceInt} ₽ отправлена автору #{$adId}!");
    }

    // Обновление карточки администратора
    $updatedAdInfo = $db->getAdInfo($adId) ?: $adInfo;
    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }
    $hasAiError = (($updatedAdInfo['ai_verdict'] ?? '') === 'error');
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedText = formatAdminCardPost($updatedAdInfo, count($photos), 'moderation', null, null);
    $editedKb = getMaxAdminCardKeyboard($adId, $authorChatId, $hasAiError, 0);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedText, $editedKb, $photoAttachments);
    }
}

/**
 * Добавление всех проверенных неопубликованных объявлений в очередь
 */
function adminAddAllToQueue(
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $adminUserId = null
): void {
    $posts = $db->getAllUnpublishedApprovedWithoutQueue();
    $count = count($posts);

    foreach ($posts as $post) {
        $pId = (int)$post['id'];
        $db->addToQueue($pId);

        $pInfo = $db->getAdInfo($pId);
        if (!$pInfo) continue;

        $pPhotos = $db->getAdPhotos($pId);
        $pAttachments = [];
        foreach ($pPhotos as $p) {
            $pAttachments[] = [
                'type'    => 'image',
                'payload' => [
                    'token' => $p['photo_id'],
                ],
            ];
        }

        $pPos = $db->getQueuePosition($pId);
        $pMid = $db->getAdminCardMessageId($pId);
        if (!empty($pMid)) {
            $pText = formatAdminCardPost($pInfo, count($pPhotos), 'queue', $pPos);
            $pKb = getMaxAdminQueueCardKeyboard($pId);
            $maxClient->editMessage($pMid, $pText, $pKb, $pAttachments);
        }

        $authorChatId = $post['chat_id'] ?? $pInfo['chat_id'] ?? null;
        if (!empty($authorChatId)) {
            $maxClient->sendMessage((string)$authorChatId, "📥 <b>Ваше объявление #{$pId} добавлено в очередь на публикацию.</b>");
        }
    }

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Добавлено в очередь: {$count} объявл.");
    }

    $adminTargetId = $adminUserId ?: (defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '');
    if (!empty($adminTargetId)) {
        $maxClient->sendMessage($adminTargetId, "📦 <b>Добавлено в очередь публикаций:</b> {$count} объявлений.");
    }
}

/**
 * Отклонение / удаление объявления администратором
 */
function adminRejectAd(
    int $adId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?string $contextMid = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    $actionDate = date('Y-m-d H:i:s');
    $db->setAdModeration($adId, 2, 0);
    $db->removeFromQueue($adId);

    $photos = $db->getAdPhotos($adId);
    $photoAttachments = [];
    foreach ($photos as $p) {
        $photoAttachments[] = [
            'type'    => 'image',
            'payload' => [
                'token' => $p['photo_id'],
            ],
        ];
    }

    // Уведомление автору
    $authorChatId = $adInfo['chat_id'];
    $authorRejectMsg = "🚫 <b>Ваше объявление #{$adId} отклонено модератором.</b>\n\nВозможные причины:\n• Не указаны обязательные контакты или цена;\n• Нарушение правил барахолки;\n• Повторное размещение дубля.";
    $maxClient->sendMessage((string)$authorChatId, $authorRejectMsg, getMaxStartKeyboard());

    // Обновление карточки админа
    $adminMid = $contextMid ?: $db->getAdminCardMessageId($adId);
    $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'rejected', null, $actionDate);

    if (!empty($adminMid)) {
        $maxClient->editMessage($adminMid, $editedAdminText, [], $photoAttachments);
    }

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Объявление #{$adId} отклонено.");
    } else {
        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        if (!empty($adminUserId)) {
            $maxClient->sendMessage($adminUserId, "🚫 <b>Объявление #{$adId} отклонено/удалено.</b>");
        }
    }
}

/**
 * Запуск режима редактирования объявления админом
 */
function adminStartEdit(
    int $adId,
    string|int $adminUserId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
        }
        return;
    }

    $db->setCommand($adminUserId, "/edit_{$adId}");

    $editPrompt = "✏️ <b>Отправьте в ответ новый текст для объявления #{$adId}:</b>\n\n"
        . "<i>Текущий текст:</i>\n"
        . htmlspecialchars($adInfo['text'], ENT_QUOTES, 'UTF-8');

    $maxClient->sendMessage((string)$adminUserId, $editPrompt);

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Режим редактирования #{$adId}");
    }
}

/**
 * Запуск режима диалога администратора с пользователем (инкогнито)
 */
function adminStartChatWithUser(
    string|int $targetUserId,
    string|int $adminUserId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    ?int $adId = null
): void {
    $targetUserId = (string)$targetUserId;
    $adminUserId = (string)$adminUserId;

    if (empty($targetUserId)) {
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "ID пользователя не указан.");
        }
        return;
    }

    // Закрываем предыдущие сессии админа и создаем новую
    $convId = $db->startConversation($adminUserId, $targetUserId, $adId);
    $db->setCommand($adminUserId, "/admin_chat_input_{$targetUserId}");

    $userAds = $db->getUserAds($targetUserId, 1);
    $userName = !empty($userAds[0]['firstname']) ? trim($userAds[0]['firstname'] . ' ' . ($userAds[0]['lastname'] ?? '')) : "Пользователь";
    $userNick = !empty($userAds[0]['username']) ? "@{$userAds[0]['username']}" : "ID: {$targetUserId}";

    $chatPrompt = "💬 <b>Режим диалога с автором {$userName} ({$userNick})</b>\n\n"
        . "Напишите сообщение в чат — оно будет отправлено пользователю анонимно от лица бота.\n\n"
        . "Для выхода или отмены нажмите кнопку ниже или отправьте команду /stopchat.";

    $maxClient->sendMessage($adminUserId, $chatPrompt, getMaxAdminChatKeyboard($targetUserId));

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Чат с автором ID: {$targetUserId}");
    }
}

/**
 * Остановка режима диалога администратора и пользователя
 */
function adminStopChat(
    string|int $actorUserId,
    ?string $targetUserId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null,
    bool $initiatedByAdmin = true
): void {
    $actorUserId = (string)$actorUserId;

    // Ищем активную сессию
    $conv = $initiatedByAdmin 
        ? $db->getActiveConversationByAdmin($actorUserId) 
        : $db->getActiveConversationByUser($actorUserId);

    if (!$conv && !empty($targetUserId)) {
        $conv = $db->getActiveConversationByUser((string)$targetUserId);
    }

    if ($conv) {
        $convId = (int)$conv['id'];
        $adminId = (string)$conv['admin_id'];
        $userId = (string)$conv['user_id'];

        $db->closeConversation($convId);
        $db->clearUserCommand($adminId);
        $db->clearUserCommand($userId);

        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Диалог завершен.");
        }

        if ($initiatedByAdmin) {
            $maxClient->sendMessage($adminId, "⏹ <b>Диалог с пользователем <code>{$userId}</code> успешно завершен.</b>", getMaxStartKeyboard());
            $maxClient->sendMessage($userId, "⏹ <b>Диалог с администратором завершен.</b>\nВы вернулись в главное меню.", getMaxStartKeyboard());
        } else {
            $maxClient->sendMessage($adminId, "ℹ️ <b>Пользователь <code>{$userId}</code> завершил диалог.</b>", getMaxStartKeyboard());
            $maxClient->sendMessage($userId, "⏹ <b>Диалог завершен.</b> Вы вернулись в главное меню.", getMaxStartKeyboard());
        }
        return;
    }

    // Если сессия не найдена в БД, но есть команда
    $db->clearUserCommand($actorUserId);
    if (!empty($targetUserId)) {
        $db->clearUserCommand($targetUserId);
    }

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Диалог не был активен.");
    }
    $maxClient->sendMessage($actorUserId, "Диалог завершен. Вы вернулись в главное меню.", getMaxStartKeyboard());
}

/**
 * Асинхронный запуск фонового раннера рассылки (CLI)
 */
function launchBroadcastRunnerAsync(int $broadcastId): void {
    $scriptPath = __DIR__ . '/scripts/broadcast_runner.php';
    $phpBinary = PHP_BINARY ?: 'php';
    if (stripos(PHP_OS, 'WIN') === 0) {
        pclose(popen("start /B \"\" \"{$phpBinary}\" \"{$scriptPath}\" {$broadcastId} > NUL 2>&1", "r"));
    } else {
        exec("nohup \"{$phpBinary}\" \"{$scriptPath}\" {$broadcastId} > /dev/null 2>&1 &");
    }
}

/**
 * Старт интерактивного мастера рассылки для администратора
 */
function adminStartBroadcastWizard(string|int $userId, MaxApiClient $maxClient, Db $db, ?string $callbackId = null): void {
    // Проверяем, нет ли уже выполняющейся рассылки
    $runningBc = $db->getActiveRunningBroadcast();
    if ($runningBc) {
        $msg = "⚠️ <b>Внимание: уже выполняется рассылка #{$runningBc['id']}!</b>\n\n"
             . "Дождитесь ее завершения или выполните экстренную остановку: /stopbroadcast";
        if ($callbackId) {
            $maxClient->sendAnswer($callbackId, "Уже выполняется рассылка #{$runningBc['id']}");
        }
        $maxClient->sendMessage((string)$userId, $msg, getMaxStartKeyboard());
        return;
    }

    $db->setCommand($userId, '/broadcast');
    $prompt = "📢 <b>Создание массовой рассылки</b>\n\n"
            . "Введите текст сообщения для рассылки.\n"
            . "Поддерживается форматирование HTML (жирный, курсив, ссылки).\n\n"
            . "<i>Для отмены отправьте /stopbroadcast или нажмите кнопку ниже 👇</i>";

    if ($callbackId) {
        $maxClient->sendAnswer($callbackId);
    }
    $maxClient->sendMessage((string)$userId, $prompt, getMaxBroadcastCancelKeyboard());
}

/**
 * Обработка ввода текста рассылки
 */
function adminHandleBroadcastText(string|int $userId, string $text, MaxApiClient $maxClient, Db $db): void {
    $cleanText = trim($text);
    if ($cleanText === '/stopbroadcast' || $cleanText === '/cancelbroadcast' || $cleanText === '/stop' || $cleanText === 'Отмена') {
        adminCancelBroadcast($userId, null, $maxClient, $db);
        return;
    }

    if (empty($cleanText)) {
        $maxClient->sendMessage((string)$userId, "Пожалуйста, отправьте текст сообщения для рассылки.", getMaxBroadcastCancelKeyboard());
        return;
    }

    $bcId = $db->createBroadcast($cleanText, 'none', '', 'draft');
    if (!$bcId) {
        $maxClient->sendMessage((string)$userId, "❌ Ошибка при создании черновика рассылки в БД.", getMaxStartKeyboard());
        $db->clearUserCommand($userId);
        return;
    }

    $db->setCommand($userId, "/broadcast_media_{$bcId}");

    $prompt = "✅ <b>Текст рассылки сохранен (ID: #{$bcId})!</b>\n\n"
            . "Теперь вы можете прикрепить <b>1 фото</b> или <b>1 видео</b> через скрепку, либо нажать <b>«Без медиа»</b>.\n\n"
            . "<i>Команды:</i>\n"
            . "• /skip — отправить только текст\n"
            . "• /stopbroadcast — отменить рассылку";

    $maxClient->sendMessage((string)$userId, $prompt, getMaxBroadcastMediaKeyboard($bcId));
}

/**
 * Сохранение медиавложения, перевод рассылки в статус 'ready' и отправка точного WYSIWYG-предпросмотра
 */
function adminSetBroadcastMediaAndPreview(
    string|int $userId,
    int $bcId,
    string $mediaType,
    string $mediaToken,
    MaxApiClient $maxClient,
    Db $db
): void {
    $db->updateBroadcastMedia($bcId, $mediaType, $mediaToken);
    $db->updateBroadcastStatus($bcId, 'ready');
    $db->setCommand($userId, "/broadcast_ready_{$bcId}");

    $bcData = $db->getBroadcastData($bcId);
    if (!$bcData) {
        $maxClient->sendMessage((string)$userId, "❌ Ошибка: данные рассылки #{$bcId} не найдены.", getMaxStartKeyboard());
        $db->clearUserCommand($userId);
        return;
    }

    // Формируем вложение в формате MAX API
    $previewAttachments = [];
    if ($mediaType === 'image' && !empty($mediaToken)) {
        $previewAttachments[] = [
            'type'    => 'image',
            'payload' => ['token' => $mediaToken],
        ];
    } elseif ($mediaType === 'video' && !empty($mediaToken)) {
        $previewAttachments[] = [
            'type'    => 'video',
            'payload' => ['token' => $mediaToken],
        ];
    }

    // 1. Отправляем точный WYSIWYG-предпросмотр сообщения
    $maxClient->sendMessage((string)$userId, "👁 <b>ТОЧНЫЙ ПРЕДПРОСМОТР СООБЩЕНИЯ РАССЫЛКИ:</b>");
    $maxClient->sendMessage((string)$userId, $bcData['message'], [], $previewAttachments);

    // 2. Отправляем карточку подтверждения и запуска
    $activeUsers = $db->getActiveUsers();
    $activeCount = count($activeUsers);

    $mediaLabel = 'Без медиа (только текст)';
    if ($mediaType === 'image') {
        $mediaLabel = '1 фото (image)';
    } elseif ($mediaType === 'video') {
        $mediaLabel = '1 видео (video)';
    }

    $readyCard = "📋 <b>Рассылка #{$bcId} готова к запуску!</b>\n\n"
        . "📎 Вложение: {$mediaLabel}\n"
        . "👥 Адресатов: <b>{$activeCount}</b> активных пользователей.\n\n"
        . "Для старта нажмите кнопку ниже или введите: <code>/startbroadcast{$bcId}</code>\n"
        . "Для отмены: <code>/stopbroadcast</code>";

    $maxClient->sendMessage((string)$userId, $readyCard, getMaxBroadcastReadyKeyboard($bcId));
}

/**
 * Обработка шага прикрепления медиа (фото / видео / /skip)
 */
function adminHandleBroadcastMedia(
    string|int $userId,
    int $bcId,
    array $attachments,
    string $text,
    MaxApiClient $maxClient,
    Db $db
): void {
    $cleanText = trim($text);

    // Отмена
    if ($cleanText === '/stopbroadcast' || $cleanText === '/cancelbroadcast' || $cleanText === '/stop' || $cleanText === 'Отмена') {
        adminCancelBroadcast($userId, $bcId, $maxClient, $db);
        return;
    }

    // Пропуск медиа (/skip)
    if ($cleanText === '/skip' || mb_strtolower($cleanText) === 'без медиа' || mb_strtolower($cleanText) === 'пропустить') {
        adminSetBroadcastMediaAndPreview($userId, $bcId, 'none', '', $maxClient, $db);
        return;
    }

    // Поиск фото или видео во вложениях
    $mediaType = 'none';
    $mediaToken = '';

    foreach ($attachments as $att) {
        $type = $att['type'] ?? '';
        $token = $att['payload']['token'] ?? $att['payload']['url'] ?? '';
        if ($type === 'image' && !empty($token)) {
            $mediaType = 'image';
            $mediaToken = $token;
            break;
        }
        if ($type === 'video' && !empty($token)) {
            $mediaType = 'video';
            $mediaToken = $token;
            break;
        }
    }

    if ($mediaType !== 'none') {
        adminSetBroadcastMediaAndPreview($userId, $bcId, $mediaType, $mediaToken, $maxClient, $db);
        return;
    }

    $warn = "⚠️ Прикрепите <b>1 фото</b> или <b>1 видео</b> через скрепку, либо отправьте <b>/skip</b> (или нажмите кнопку «Без медиа»).";
    $maxClient->sendMessage((string)$userId, $warn, getMaxBroadcastMediaKeyboard($bcId));
}

/**
 * Запуск рассылки в фоновом режиме через CLI-раннер
 */
function adminLaunchBroadcast(
    string|int $userId,
    int $bcId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null
): void {
    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Запуск рассылки #{$bcId}...");
    }

    $bcData = $db->getBroadcastData($bcId);
    if (!$bcData) {
        $maxClient->sendMessage((string)$userId, "⚠️ Рассылка #{$bcId} не найдена в базе данных.", getMaxStartKeyboard());
        $db->clearUserCommand($userId);
        return;
    }

    if ($bcData['status'] === 'running') {
        $maxClient->sendMessage((string)$userId, "⚠️ Рассылка #{$bcId} уже выполняется в фоновом режиме.");
        return;
    }

    if (!in_array($bcData['status'], ['ready', 'draft'])) {
        $maxClient->sendMessage((string)$userId, "⚠️ Рассылка #{$bcId} уже имеет статус «{$bcData['status']}» и не может быть запущена повторно.", getMaxStartKeyboard());
        return;
    }

    // Проверяем, не выполняется ли другая рассылка прямо сейчас
    $runningBc = $db->getActiveRunningBroadcast();
    if ($runningBc && (int)$runningBc['id'] !== $bcId) {
        $maxClient->sendMessage((string)$userId, "⚠️ В данный момент уже выполняется рассылка #{$runningBc['id']}.\nДождитесь ее завершения или остановите: /stopbroadcast");
        return;
    }

    // Проверяем наличие целевой аудитории
    $activeUsers = $db->getActiveUsers();
    $totalCount = count($activeUsers);
    if ($totalCount === 0) {
        $maxClient->sendMessage((string)$userId, "⚠️ В базе данных нет активных пользователей для рассылки (bufer_baraholka_bot пуст или все деактивированы).", getMaxStartKeyboard());
        return;
    }

    // Переводим рассылку в статус 'running' и сбрасываем состояние админа
    $db->updateBroadcastStatus($bcId, 'running', $totalCount);
    $db->clearUserCommand($userId);

    // Запускаем фоновый CLI-раннер
    launchBroadcastRunnerAsync($bcId);

    $launchMsg = "🚀 <b>Рассылка #{$bcId} успешно запущена в фоне!</b>\n\n"
        . "👥 Всего адресатов: <b>{$totalCount}</b>\n"
        . "⏱ Скорость отправки: ~18–20 сообщений/сек (троттлинг 50 мс)\n\n"
        . "ℹ️ <i>По завершении бот пришлет подробный отчет о доставке.\nДля экстренной остановки отправьте /stopbroadcast</i>";

    $maxClient->sendMessage((string)$userId, $launchMsg, getMaxStartKeyboard());
}

/**
 * Отмена подготовки рассылки или экстренная остановка активной рассылки
 */
function adminCancelBroadcast(
    string|int $userId,
    ?int $bcId,
    MaxApiClient $maxClient,
    Db $db,
    ?string $callbackId = null
): void {
    if ($callbackId) {
        $maxClient->sendAnswer($callbackId, "Остановка / отмена рассылки...");
    }

    // 1. Проверяем, выполняется ли рассылка прямо сейчас
    $runningBc = $db->getActiveRunningBroadcast();
    if ($runningBc) {
        $runningId = (int)$runningBc['id'];
        $db->updateBroadcastStatus($runningId, 'cancelled');
        $db->clearUserCommand($userId);

        $stopMsg = "⏹ <b>Сигнал экстренной остановки отправлен для рассылки #{$runningId}!</b>\n\n"
            . "Фоновый процесс прерывает отправку сообщений и вскоре пришлет отчет с метриками.";
        $maxClient->sendMessage((string)$userId, $stopMsg, getMaxStartKeyboard());
        return;
    }

    // 2. Если передан конкретный ID рассылки в статусе draft или ready
    if ($bcId) {
        $db->updateBroadcastStatus($bcId, 'cancelled');
    }

    // 3. Проверяем FSM-состояние администратора
    $userCmd = $db->getUserCommand($userId);
    if (preg_match('/^\/broadcast_(?:media|ready)_(\d+)$/', $userCmd, $m)) {
        $targetId = (int)$m[1];
        $db->updateBroadcastStatus($targetId, 'cancelled');
    }

    $db->clearUserCommand($userId);
    $cancelMsg = "⏹ <b>Рассылка отменена.</b> Вы вернулись в главное меню.";
    $maxClient->sendMessage((string)$userId, $cancelMsg, getMaxStartKeyboard());
}

/**
 * Обработка сообщений из каналов, чатов обсуждений и веток комментариев:
 * Автоматическая модерация стоп-слов, удаление сообщений, логирование и оповещение администратора.
 *
 * @param array $update Входящее событие MAX API
 * @param MaxApiClient $maxClient Клиент MAX API
 * @param Db $db Экземпляр БД
 * @return void
 */
function handleGroupCommentModeration(array $update, MaxApiClient $maxClient, Db $db, ?string $overrideAdminId = null, ?bool $exemptAdmin = null): void
{
    // 1. Проверяем, включена ли автомодерация комментариев
    if (defined('COMMENTS_MODERATION_ENABLED') && !COMMENTS_MODERATION_ENABLED) {
        return;
    }

    $message   = $update['message'] ?? [];
    $sender    = $message['sender'] ?? ($update['sender'] ?? ($update['user'] ?? []));
    $recipient = $message['recipient'] ?? ($update['recipient'] ?? []);
    $body      = $message['body'] ?? ($message ?? []);

    $chatId     = (string)($recipient['chat_id'] ?? ($update['chat_id'] ?? ''));
    $chatType   = (string)($recipient['chat_type'] ?? '');
    $postId     = (string)($recipient['post_id'] ?? ($update['post_id'] ?? ''));
    $userId     = (string)($sender['user_id'] ?? ($update['user_id'] ?? ''));
    $userName   = (string)($sender['name'] ?? ($update['user']['name'] ?? ''));
    $userNick   = (string)($sender['username'] ?? ($update['user']['username'] ?? ''));
    $mid        = (string)($body['mid'] ?? ($message['mid'] ?? ($update['mid'] ?? ($update['message_id'] ?? ''))));
    $text       = trim((string)($body['text'] ?? ($message['text'] ?? '')));

    // Личные диалоги с ботом никогда не являются комментариями канала
    if ($chatType === 'dialog') {
        return;
    }

    // 2. Проверяем фильтр по целевому чату, если MAX_COMMENTS_CHAT_ID настроен и не равен '0'
    $targetCommentsChatId = defined('MAX_COMMENTS_CHAT_ID') ? (string)MAX_COMMENTS_CHAT_ID : '0';
    if (!empty($targetCommentsChatId) && $targetCommentsChatId !== '0') {
        if ($chatId !== $targetCommentsChatId) {
            return;
        }
    }

    // 3. Проверка сообщения: требуется наличие mid и текста
    if (empty($mid) || $text === '') {
        return;
    }

    // 3.1. Избегаем модерации собственных сообщений бота
    $botName = defined('MAX_BOT_NAME') ? ltrim(MAX_BOT_NAME, '@') : '';
    if (!empty($sender['is_bot']) || (!empty($botName) && !empty($userNick) && strcasecmp(ltrim($userNick, '@'), $botName) === 0)) {
        return;
    }

    // 3.2. Сообщения администратора
    $adminUserId = $overrideAdminId !== null
        ? $overrideAdminId
        : (defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '0');

    // Флаг COMMENTS_MODERATION_DELETE_ADMIN:
    // true  — проверять и удалять запрещенные комментарии админа (удобно для тестов)
    // false — не трогать и не удалять комментарии администратора
    $deleteAdmin = true;
    if (defined('COMMENTS_MODERATION_DELETE_ADMIN')) {
        $deleteAdmin = (bool)COMMENTS_MODERATION_DELETE_ADMIN;
    } elseif (defined('COMMENTS_MODERATION_EXEMPT_ADMIN')) {
        $deleteAdmin = !(bool)COMMENTS_MODERATION_EXEMPT_ADMIN;
    }

    $shouldExemptAdmin = $exemptAdmin !== null ? $exemptAdmin : !$deleteAdmin;
    if ($shouldExemptAdmin && !empty($userId) && $adminUserId !== '0' && $userId === $adminUserId) {
        return;
    }

    // 4. Проверка текста через CommentModerator
    $verdict = CommentModerator::check($text);
    if (empty($verdict) || empty($verdict['is_forbidden'])) {
        return;
    }

    $matchedWord   = (string)($verdict['matched_word'] ?? '');
    $category      = (string)($verdict['category'] ?? 'blacklist');
    $categoryTitle = (string)($verdict['category_title'] ?? ($verdict['category'] ?? 'Стоп-слова'));

    // 4.1. Если автор не передан в вебхуке (специфика MAX API для comment_created),
    // запрашиваем информацию о комментарии через официальный метод GET /messages/{postId}/comments/{commentId}
    if (empty($userId)) {
        if (!empty($postId)) {
            $commentInfo = $maxClient->getComment($postId, $mid);
            $apiSender = $commentInfo['data']['sender'] ?? ($commentInfo['sender'] ?? []);
            if (!empty($apiSender['user_id'])) {
                $userId   = (string)$apiSender['user_id'];
                $userName = (string)($apiSender['name'] ?? ($apiSender['first_name'] ?? ''));
                $userNick = (string)($apiSender['username'] ?? '');
            }
        }
        if (empty($userId)) {
            $msgInfo = $maxClient->getMessage($mid);
            if (!empty($msgInfo['data']['message'])) {
                $apiSender = $msgInfo['data']['message']['sender'] ?? [];
                if (!empty($apiSender['user_id'])) {
                    $userId   = (string)$apiSender['user_id'];
                    $userName = (string)($apiSender['name'] ?? '');
                    $userNick = (string)($apiSender['username'] ?? '');
                }
            }
        }

        // Повторная проверка администратора после получения данных об авторе
        if ($shouldExemptAdmin && !empty($userId) && $adminUserId !== '0' && $userId === $adminUserId) {
            return;
        }
    }

    // 5. Немедленное удаление сообщения через MAX API
    // Для комментариев в канале используется официальный метод DELETE /messages/{messageId}/comments?comment_id=...
    if (!empty($postId)) {
        $delRes = $maxClient->deleteComment($postId, $mid);
        if (empty($delRes['ok']) && empty($delRes['data']['success'])) {
            $fallbackRes = $maxClient->deleteMessage($mid, $chatId);
            if (!empty($fallbackRes['ok']) || !empty($fallbackRes['data']['success'])) {
                $delRes = $fallbackRes;
            }
        }
    } else {
        $delRes = $maxClient->deleteMessage($mid, $chatId);
    }
    $delOk  = (!empty($delRes['ok']) && (!isset($delRes['data']['success']) || $delRes['data']['success'] !== false))
             || (!isset($delRes['error']) && !empty($delRes));

    // 6. Логирование инцидента в файл logs/comments_moderation.log
    $delStatusStr = $delOk
        ? 'SUCCESS'
        : sprintf(
            'FAILED [code=%s, err=%s, resp=%s]',
            $delRes['code'] ?? 'none',
            $delRes['error'] ?? 'none',
            json_encode($delRes['data'] ?? [], JSON_UNESCAPED_UNICODE)
        );

    $logMsg = sprintf(
        "Удален комментарий: mid=%s, chat_id=%s, post_id=%s, author=%s (id=%s, @%s), category=%s, word='%s', del_status=%s, text='%s'",
        $mid,
        $chatId,
        $postId ?: 'none',
        $userName ?: 'Скрыт MAX',
        $userId ?: 'none',
        $userNick ?: 'none',
        $category,
        $matchedWord,
        $delStatusStr,
        addcslashes(mb_substr($text, 0, 150), "\r\n\t")
    );
    maxLog($logMsg, 'comments_moderation.log');

    // 7. Сохранение записи в базу данных (comments_moderation_log)
    $db->logDeletedComment(
        $chatId,
        $mid,
        $userId ?: '0',
        $userName ?: 'Автор комментария',
        $userNick ?: null,
        $text,
        $matchedWord,
        $category
    );

    // 8. Уведомление администратора в личный диалог с ботом
    $notifyAdmin = defined('COMMENTS_MODERATION_NOTIFY_ADMIN') ? COMMENTS_MODERATION_NOTIFY_ADMIN : true;
    if ($notifyAdmin && !empty($adminUserId) && $adminUserId !== '0') {
        $cleanWord     = FormChars($matchedWord);
        $cleanCategory = FormChars($categoryTitle);
        $actionTime    = date('Y-m-d H:i:s');
        $escapedText   = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';
        $channelUrl  = "https://max.ru/{$channelName}";

        // Блок информации об авторе
        if (!empty($userId)) {
            $cleanUserName = FormChars($userName ?: 'Пользователь');
            $cleanUserNick = !empty($userNick) ? ' (@' . ltrim(FormChars($userNick), '@') . ')' : '';
            $authorLine = "👤 <b>Отправитель:</b> {$cleanUserName}{$cleanUserNick} (ID: <code>{$userId}</code>)";
        } else {
            $authorLine = "👤 <b>Отправитель:</b> <i>Скрыт платформой MAX (комментарий в канале)</i>";
        }

        // Блок информации об объявлении (посте)
        $adInfo = !empty($postId) ? $db->getAdByChannelMessageId($postId) : null;
        if ($adInfo) {
            $adId = (int)$adInfo['id'];
            $adPrice = !empty($adInfo['price']) ? ' — ' . number_format((float)$adInfo['price'], 0, '.', ' ') . ' ₽' : '';
            $adSnippet = mb_substr(strip_tags($adInfo['text']), 0, 50) . '...';
            $adSnippetClean = FormChars($adSnippet);
            $postLine = "📌 <b>Под объявлением:</b> #{$adId} («{$adSnippetClean}»{$adPrice})\n";
        } elseif (!empty($postId)) {
            $postLine = "📌 <b>ID поста в канале:</b> <code>" . FormChars($postId) . "</code>\n";
        } else {
            $postLine = "";
        }

        // Статус операции удаления
        if ($delOk) {
            $statusLine = "✅ <b>Удаление:</b> Выполнено";
        } elseif (!empty($delRes['error'])) {
            $statusLine = "⚠️ <b>Удаление:</b> Не выполнено API (" . FormChars($delRes['error']) . ")";
        } else {
            $statusLine = "⚠️ <b>Удаление:</b> Не выполнено API (ошибка запроса)";
        }

        $adminCardText = "🚨 <b>Запрещенный комментарий в канале (Автомодерация)</b>\n\n"
            . "📢 <b>Канал:</b> <a href=\"{$channelUrl}\">@{$channelName}</a>\n"
            . $postLine
            . $authorLine . "\n"
            . "⛔ <b>Категория:</b> {$cleanCategory}\n"
            . "🎯 <b>Сработавший триггер:</b> <code>{$cleanWord}</code>\n"
            . $statusLine . "\n\n"
            . "📝 <b>Текст комментария:</b>\n"
            . "<blockquote>{$escapedText}</blockquote>\n\n"
            . "⏰ <b>Время:</b> {$actionTime}";

        $adminKeyboard = getMaxCommentModerationKeyboard($chatId, $userNick, $userId, $channelUrl);

        $maxClient->sendMessage($adminUserId, $adminCardText, $adminKeyboard);
    }
}

/**
 * Отправка объявления по стандартному маршруту бесплатной публикации (в ленту через проверку администратором)
 */
/**
 * Отправка карточки объявления администратору с сохранением message_id
 */
function sendAdminAdCard(
    int $adId,
    string|int $userId,
    array $adInfo,
    array $photos,
    string $status,
    ?int $queuePos,
    ?array $aiAnalysis,
    array $adminKeyboard,
    Db $db,
    MaxApiClient $maxClient
): void {
    $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
    if (!empty($adminUserId) && $adminUserId !== '0') {
        $userStats = $db->getUserAdStats($userId);
        $adminText = formatAdminCardPost($adInfo, count($photos), $status, $queuePos, null, $aiAnalysis, $userStats);
        $adminAttachments = [];
        foreach ($photos as $p) {
            $adminAttachments[] = [
                'type'    => 'image',
                'payload' => [
                    'token' => $p['photo_id'],
                ],
            ];
        }
        $res = $maxClient->sendMessage($adminUserId, $adminText, $adminKeyboard, $adminAttachments);

        if (!empty($res['data']['message']['body']['mid'])) {
            $mid = $res['data']['message']['body']['mid'];
            $db->saveAdminCardMessageId($adId, $mid);
        }
    } else {
        maxLog("[WARNING] MAX_ADMIN_USER_ID не настроен в config.php. Модерация пропущена.", 'errors.log');
    }
}

function processFreeAdSubmission(
    int $adId,
    string|int $userId,
    Db $db,
    MaxApiClient $maxClient,
    ?string $callbackId = null,
    ?string $msgId = null
): void {
    $adInfo = $db->getAdInfo($adId);
    if (!$adInfo) {
        if (!empty($callbackId)) {
            $maxClient->sendAnswer($callbackId, "Объявление не найдено.");
        }
        return;
    }

    $photos = $db->getAdPhotos($adId);

    // Успешная отправка на модерацию
    $db->setAdModeration($adId, 1, 0);
    $db->clearUserCommand($userId);

    if (!empty($callbackId)) {
        $maxClient->sendAnswer($callbackId, 'Объявление отправлено на модерацию!');
    }

    // ИИ-анализ объявления при включенном режиме советника, модерации или авто-очереди
    $aiAnalysis = null;
    $aiAdvisoryMode = defined('AI_ADVISORY_MODE') && AI_ADVISORY_MODE;
    $aiModerationEnabled = defined('AI_MODERATION_ENABLED') && AI_MODERATION_ENABLED;
    $aiAutoQueueFree = defined('AI_AUTO_QUEUE_FREE') && AI_AUTO_QUEUE_FREE;
    $aiAutoQueueCommercial = defined('AI_AUTO_QUEUE_COMMERCIAL') && AI_AUTO_QUEUE_COMMERCIAL;

    if ($aiAdvisoryMode || $aiModerationEnabled || $aiAutoQueueFree || $aiAutoQueueCommercial) {
        try {
            require_once __DIR__ . '/classes/AiModerator.php';
            $aiModerator = new AiModerator();
            $aiAnalysis = $aiModerator->analyzeAdText($adInfo['text'] ?? '', $adInfo['phone'] ?? null);
            if (!empty($aiAnalysis['success'])) {
                $db->saveAiVerdict(
                    (int)$adId,
                    $aiAnalysis['verdict'],
                    $aiAnalysis['reason'] ?? null,
                    $aiAnalysis['confidence'] ?? null
                );
                $adInfo['ai_verdict']    = $aiAnalysis['verdict'];
                $adInfo['ai_comment']    = $aiAnalysis['reason'] ?? null;
                $adInfo['ai_confidence'] = $aiAnalysis['confidence'] ?? null;
            } else {
                $errReason = !empty($aiAnalysis['reason']) ? $aiAnalysis['reason'] : 'Ошибка проверки ИИ';
                $db->saveAiVerdict((int)$adId, 'error', $errReason, 0.0);
                $adInfo['ai_verdict']    = 'error';
                $adInfo['ai_comment']    = $errReason;
                $adInfo['ai_confidence'] = 0.0;
            }
        } catch (\Throwable $e) {
            $errReason = $e->getMessage();
            maxLog("[AI Moderation Exception] adId={$adId}: " . $errReason, 'ai_errors.log');
            $db->saveAiVerdict((int)$adId, 'error', $errReason, 0.0);
            $adInfo['ai_verdict']    = 'error';
            $adInfo['ai_comment']    = $errReason;
            $adInfo['ai_confidence'] = 0.0;
            $aiAnalysis = [
                'success'    => false,
                'verdict'    => 'error',
                'reason'     => $errReason,
                'confidence' => 0.0,
            ];
        }
    }

    // БОЕВОЙ РЕЖИМ ИИ (AI_MODERATION_ENABLED = true)
    if ($aiModerationEnabled && !empty($aiAnalysis['success'])) {
        $verdict = $aiAnalysis['verdict'] ?? 'free';

        if ($verdict === 'banned') {
            $db->setAdModeration($adId, 2, 0);
            $db->clearUserCommand($userId);
            $bannedReason = !empty($aiAnalysis['reason']) ? htmlspecialchars($aiAnalysis['reason']) : 'Обнаружено нарушение правил сервиса';
            $bannedNotify = "🚫 <b>Ваше объявление не может быть опубликовано!</b>\n\n"
                . "Система автоматической модерации выявила недопустимый контент:\n"
                . "• <b>Причина:</b> {$bannedReason}\n\n"
                . "Пожалуйста, скорректируйте текст согласно правилам и попробуйте снова.";
            if (!empty($msgId)) {
                $maxClient->editMessage($msgId, $bannedNotify, getMaxStartKeyboard());
            } else {
                $maxClient->sendMessage((string)$userId, $bannedNotify, getMaxStartKeyboard());
            }
            return;
        }

        $yookassaEnabled = defined('YOOKASSA_ENABLED') && YOOKASSA_ENABLED;
        if ($verdict === 'commercial' && $yookassaEnabled && (int)($adInfo['pay_status'] ?? 0) === 0) {
            require_once __DIR__ . '/classes/YooKassaClient.php';
            $price = defined('AD_COMMERCIAL_PRICE') ? (float)AD_COMMERCIAL_PRICE : 100.00;
            $yooClient = new YooKassaClient();
            $payment = $yooClient->createPayment(
                $adId,
                (string)$userId,
                $price,
                "Оплата коммерческой публикации #{$adId}"
            );

            if ($payment && !empty($payment['confirmation_url'])) {
                $db->saveYookassaPayment($adId, $payment['payment_id'], $payment['confirmation_url']);
                $commReason = !empty($aiAnalysis['reason']) ? htmlspecialchars($aiAnalysis['reason']) : 'Реклама платных товаров или услуг';
                $commPriceFormatted = number_format($price, 0, '.', ' ');
                $payMsg = "💼 <b>Ваше объявление определено как коммерческое</b>\n\n"
                    . "• <b>Причина:</b> {$commReason}\n"
                    . "• <b>Стоимость публикации:</b> {$commPriceFormatted} ₽\n\n"
                    . "Для размещения в канале оплатите публикацию удобным способом (СБП или банковской картой) по кнопке ниже:\n"
                    . "После оплаты бот автоматически передаст объявление в канал.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $payMsg, getMaxPaymentKeyboard($payment['confirmation_url'], $adId));
                } else {
                    $maxClient->sendMessage((string)$userId, $payMsg, getMaxPaymentKeyboard($payment['confirmation_url'], $adId));
                }
                return;
            }
            $yooErr = $yooClient->getLastError();
            maxLog("[YooKassa Warning] Не удалось создать платеж для adId={$adId}: {$yooErr}", 'yookassa.log');
        }
    }

    // АВТО-ПОСТАНОВКА В ОЧЕРЕДЬ (AI_AUTO_QUEUE_FREE = true / AI_AUTO_QUEUE_COMMERCIAL = true)
    $minConfidence = defined('AI_AUTO_QUEUE_MIN_CONFIDENCE') ? (float)AI_AUTO_QUEUE_MIN_CONFIDENCE : 0.80;
    $confidence = (float)($aiAnalysis['confidence'] ?? 0.0);
    $verdict = $aiAnalysis['verdict'] ?? '';
    $isVerdictAllowedForAutoQueue = ($verdict === 'free' && $aiAutoQueueFree)
        || ($verdict === 'commercial' && $aiAutoQueueCommercial);

    if (
        $isVerdictAllowedForAutoQueue
        && !empty($aiAnalysis['success'])
        && $confidence >= $minConfidence
        && (int)($adInfo['post'] ?? 0) === 0
    ) {
        if (!$db->isInQueue($adId)) {
            $db->addToQueue($adId);
        }
        $db->setAdModeration($adId, 1, 0);
        $queuePos = $db->getQueuePosition($adId);

        maxLog("[AI Auto-Queue] adId={$adId}, verdict={$verdict}, confidence={$confidence}, queuePos={$queuePos}");

        $queueNotify = "✅ <b>Объявление #{$adId} прошло проверку и добавлено в очередь на публикацию!</b>\n"
            . "📌 <b>Позиция в очереди:</b> {$queuePos}\n\n"
            . "Оно будет опубликовано в канале барахолки автоматически по расписанию.";

        if (!empty($msgId)) {
            $maxClient->editMessage($msgId, $queueNotify, getMaxStartKeyboard());
        } else {
            $maxClient->sendMessage((string)$userId, $queueNotify, getMaxStartKeyboard());
        }

        sendAdminAdCard(
            $adId,
            $userId,
            $adInfo,
            $photos,
            'queue',
            $queuePos,
            $aiAnalysis,
            getMaxAdminQueueCardKeyboard($adId),
            $db,
            $maxClient
        );
        return;
    }

    // СТАНДАРТНЫЙ МАРШРУТ
    $userNotify = "✅ <b>Объявление #{$adId} отправлено на модерацию!</b>\n\n"
        . "Администратор проверит ваше объявление в ближайшее время.\n"
        . "После одобрения оно будет автоматически опубликовано в канале барахолки.\n"
        . "Мы пришлем вам уведомление!";

    if (!empty($msgId)) {
        $maxClient->editMessage($msgId, $userNotify, getMaxStartKeyboard());
    } else {
        $maxClient->sendMessage((string)$userId, $userNotify, getMaxStartKeyboard());
    }

    // Отправка администратору бота (MAX_ADMIN_USER_ID)
    $hasAiError = (($adInfo['ai_verdict'] ?? '') === 'error' || ($aiAnalysis['verdict'] ?? '') === 'error');
    $payStatus = (int)($adInfo['pay_status'] ?? 0);
    $pinStatus = $adInfo['pin_status'] ?? 'none';
    $adminKeyboard = getMaxAdminCardKeyboard($adId, $adInfo['chat_id'] ?? '', $hasAiError, $payStatus, $pinStatus);
    sendAdminAdCard(
        $adId,
        $userId,
        $adInfo,
        $photos,
        'moderation',
        null,
        $aiAnalysis,
        $adminKeyboard,
        $db,
        $maxClient
    );
}

/**
 * Проверяет, исчерпан ли суточный лимит объявлений пользователя.
 * При превышении отправляет уведомление и возвращает true.
 */
function isAdDailyLimitExceeded(string|int $userId, MaxApiClient $maxClient, Db $db): bool
{
    $dailyLimit = getAdDailyLimit();
    if ($dailyLimit <= 0) {
        return false;
    }

    $todayAds = $db->countTodayAds($userId);
    if ($todayAds >= $dailyLimit) {
        $limitMsg = "⚠️ <b>Лимит исчерпан:</b> вы уже отправили {$dailyLimit} объявлений сегодня.\nЛимит сбрасывается ежедневно в 00:00.\nДля возврата в меню нажмите /start.";
        $maxClient->sendMessage((string)$userId, $limitMsg, getMaxStartKeyboard());
        return true;
    }

    return false;
}

/**
 * Основная функция обработки события от MAX API
 *
 * @param array $update Данные события (из JSON вебхука или updates)
 * @param MaxApiClient $maxClient Экземпляр клиента MAX API
 * @param Db $db Экземпляр базы данных
 * @return void
 */
function handleMaxUpdate(array $update, MaxApiClient $maxClient, Db $db): void
{
    $updateType = $update['update_type'] ?? '';
    if (empty($updateType)) {
        return;
    }

    // =========================================================================
    // 1. События добавления бота и изменения прав в канале/чате
    // =========================================================================
    if ($updateType === 'bot_added' || $updateType === 'bot_admin_permissions_changed') {
        $chatId = $update['chat_id'] ?? null;
        $user = $update['user'] ?? [];
        $userId = $update['user_id'] ?? ($user['user_id'] ?? null);
        $chatType = !empty($update['is_channel']) ? 'канал' : 'чат';
        $isAdmin = !empty($update['is_admin']) ? 'Да' : 'Нет';

        $logMsg = sprintf(
            "[%s] Бот зафиксирован в %s! ID канала/чата: %s (админ: %s, user_id: %s)",
            strtoupper($updateType),
            $chatType,
            $chatId ?? 'неизвестно',
            $isAdmin,
            $userId ?? '—'
        );
        echo $logMsg . PHP_EOL;
        maxLog($logMsg, 'channel_detect.log');

        if ($chatId && $updateType === 'bot_added') {
            $welcomeText = "👋 Приветствую! Бот Барахолки успешно подключен к каналу.";
            $maxClient->sendToChat((string)$chatId, $welcomeText);
        }
        return;
    }

    // =========================================================================
    // 1.1. Событие: Запуск бота по диплинку (bot_started)
    // =========================================================================
    if ($updateType === 'bot_started') {
        $user = $update['user'] ?? [];
        $userId = $user['user_id'] ?? ($update['user_id'] ?? null);
        $userName = $user['name'] ?? ($update['name'] ?? 'Пользователь');
        $userNick = $user['username'] ?? ($update['username'] ?? '');
        $payload = trim($update['payload'] ?? '');

        maxLog(sprintf("[BOT_STARTED] userId=%s, payload=%s", $userId ?? 'null', $payload), 'bot.log');

        // Регистрация пользователя в реестре аудитории
        if (!empty($userId)) {
            $db->registerOrUpdateUser($userId, $userName, $userNick);
        }

        // Диплинк: Переход к контакту администратора (payload=admin)
        if (!empty($userId) && $payload === 'admin') {
            sendAdminContact($maxClient, $userId);
            return;
        }

        if (!empty($userId) && preg_match('/^author_(\d+)$/i', $payload, $startMatches)) {
            $adId = (int)$startMatches[1];
            $adInfo = $db->getAdInfo($adId);

            if ($adInfo) {
                $authorId = (string)($adInfo['chat_id'] ?? '');
                $authorNick = trim($adInfo['username'] ?? '', '@ ');

                if ((string)$userId !== $authorId) {
                    $contactTitle = "Продавец (#{$adId})";
                    $replyMsg = "👤 <b>Контакт продавца по объявлению #{$adId}</b>\n\n"
                        . "Нажмите на карточку контакта ниже, чтобы перейти в личный диалог с продавцом и написать ему напрямую в MAX:\n"
                        . "<i>(Добавлять номер телефона в записную книжку не требуется)</i>";

                    $contactKeyboard = [];
                    if (!empty($authorNick)) {
                        $contactKeyboard[] = [
                            [
                                'type' => 'link',
                                'text' => '💬 Написать @' . $authorNick,
                                'url'  => 'https://max.ru/' . $authorNick,
                            ]
                        ];
                    }
                    $contactKeyboard[] = [
                        [
                            'type'    => 'callback',
                            'text'    => '⬅️ Главное меню',
                            'payload' => 'btn_cancel',
                        ]
                    ];

                    $maxClient->sendContact((string)$userId, $replyMsg, $authorId, $contactTitle, $contactKeyboard);
                    return;
                }
            }
        }

        // Если payload пустой или объявление не найдено — отправляем приветствие
        if (!empty($userId)) {
            $welcomeText = "👋 Здравствуйте!\n\nДобро пожаловать в <b>Барахолку MAX</b>!\n\nВыберите действие в меню ниже 👇";
            $maxClient->sendMessage((string)$userId, $welcomeText, getMaxStartKeyboard());
        }
        return;
    }

    // =========================================================================
    // 2. Событие: Нажатие inline-кнопки (message_callback)
    // =========================================================================
    if ($updateType === 'message_callback') {
        $callback = $update['callback'] ?? [];
        $callbackId = $callback['callback_id'] 
                   ?? $update['callback_id'] 
                   ?? $callback['id'] 
                   ?? $update['id'] 
                   ?? '';
        $payload = $callback['payload'] 
                ?? $update['payload'] 
                ?? '';
        $user = $callback['user'] 
             ?? $update['user'] 
             ?? $update['sender'] 
             ?? [];
        $userId = $user['user_id'] 
               ?? $callback['user_id'] 
               ?? $update['user_id'] 
               ?? null;
        $userName = $user['name'] 
                 ?? $user['first_name'] 
                 ?? ($update['name'] ?? 'Пользователь');
        $userNick = $user['username'] 
                 ?? ($update['user']['username'] ?? ($update['username'] ?? ''));

        $msgId = $callback['message']['body']['mid'] 
            ?? $update['message']['body']['mid'] 
            ?? $callback['message_id'] 
            ?? $update['message_id'] 
            ?? null;

        maxLog(sprintf("[CALLBACK] id=%s, payload=%s, userId=%s", $callbackId, $payload, $userId ?? 'null'), 'bot.log');

        if (empty($userId) || empty($payload)) {
            maxLog("[CALLBACK_ERROR] Отсутствует userId или payload: " . json_encode($update, JSON_UNESCAPED_UNICODE), 'errors.log');
            return;
        }

        // Регистрируем или обновляем пользователя в реестре аудитории бота
        $db->registerOrUpdateUser($userId, $userName, $userNick);

        // Подтверждаем получение callback (для действий с черновиками и админских действий ответ с уведомлением отправляется в соответствующем обработчике)
        if (!empty($callbackId) 
            && !str_starts_with($payload, 'admin_approve_') 
            && !str_starts_with($payload, 'admin_reject_')
            && !str_starts_with($payload, 'cmd_')
            && !str_starts_with($payload, 'reply_user_')
            && !str_starts_with($payload, 'publish_')
            && !str_starts_with($payload, 'text_only_')
            && !str_starts_with($payload, 'delete_')
            && !str_starts_with($payload, 'add_photo_')
            && !str_starts_with($payload, 'check_pay_')
            && !str_starts_with($payload, 'cancel_ad_')
            && !str_starts_with($payload, 'pin_select_')
            && !str_starts_with($payload, 'check_pin_pay_')
            && !str_starts_with($payload, 'cancel_pin_')
            && !str_starts_with($payload, 'cmd_pin_publish_')
        ) {
            $maxClient->sendAnswer($callbackId);
        }

        // --- Главное меню: Подать объявление ---
        if ($payload === 'btn_new_ad') {
            if (isAdDailyLimitExceeded($userId, $maxClient, $db)) {
                return;
            }

            $db->setCommand($userId, '/adds');
            $prompt = "📝 <b>Шаг 1: Текст объявления</b>\n\n"
                . "Наберите на клавиатуре <b>ТОЛЬКО ТЕКСТ</b> вашего объявления.\n"
                . "Укажите название товара, подробное описание, цену и контактный телефон.\n\n"
                . "<i>Пример:</i>\n"
                . "Продается диван раскладной в отличном состоянии.\n"
                . "Цена: 5000 руб.\n"
                . "Тел: 89991234567\n\n"
                . "📷 <i>Фотографии можно будет прикрепить следующим шагом!</i>";
            $maxClient->sendMessage((string)$userId, $prompt, getMaxCancelKeyboard('btn_cancel'));
            return;
        }

        // --- Главное меню: Мои объявления ---
        if ($payload === 'btn_my_ads') {
            $myAds = $db->getUserAds($userId, 5);
            if (empty($myAds)) {
                $replyText = "📋 <b>Ваши объявления</b>\n\nУ вас пока нет поданных объявлений.";
            } else {
                $replyText = "📋 <b>Ваши последние объявления:</b>\n\n";
                foreach ($myAds as $ad) {
                    $status = '⏳ На модерации';
                    if ($ad['moder'] == 1 && $ad['post'] == 1) {
                        $status = '✅ Опубликовано в канале';
                    } elseif ($ad['moder'] == 2) {
                        $status = '🚫 Отклонено';
                    }
                    $previewText = mb_substr(strip_tags($ad['text']), 0, 50) . '...';
                    $replyText .= "• <b>#{$ad['id']}</b> ({$ad['date']}): {$status}\n  <i>{$previewText}</i>\n\n";
                }
            }
            $maxClient->sendMessage((string)$userId, $replyText, getMaxBackKeyboard());
            return;
        }

        // --- Главное меню: Правила ---
        if ($payload === 'btn_rules') {
            $adminLink = getMaxAdminDeepLink();
            $rulesText = getRulesMessageText($adminLink);
            $maxClient->sendMessage((string)$userId, $rulesText, getMaxRulesKeyboard());
            return;
        }

        // --- Главное меню: Написать админу ---
        if ($payload === 'btn_contact_admin') {
            sendAdminContact($maxClient, $userId);
            return;
        }

        // --- Отмена действия / В главное меню ---
        if ($payload === 'btn_cancel' || $payload === 'cancel') {
            $draftId = $db->getDraftId($userId);
            if ($draftId) {
                $db->deleteAd($draftId);
            }
            $db->clearUserCommand($userId);
            $maxClient->sendMessage((string)$userId, "Действие отменено. Вы вернулись в главное меню.", getMaxStartKeyboard());
            return;
        }

        // --- Добавление фото: add_photo_{id} ---
        if (str_starts_with($payload, 'add_photo_')) {
            $adId = (int)str_replace('add_photo_', '', $payload);
            $adInfo = $db->getAdInfo($adId);

            if (!$adInfo || (string)($adInfo['chat_id'] ?? '') !== (string)$userId) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Объявление не найдено или у вас нет прав.");
                }
                return;
            }

            $moder = (int)($adInfo['moder'] ?? 0);
            $post  = (int)($adInfo['post'] ?? 0);
            if ($moder !== 0 || $post !== 0) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Объявление уже находится на модерации. Добавление фото невозможно.");
                }
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, "⏳ <b>Объявление #{$adId} уже передано на модерацию.</b>\nДобавление фото невозможно.", []);
                }
                return;
            }

            $db->setCommand($userId, '/addphoto');

            $photoMsg = "📷 <b>Шаг 2: Добавление фотографий</b>\n\n"
                . "Прикрепите одну или несколько фотографий к объявлению, используя иконку <b>«Скрепка»</b>.\n\n"
                . "Максимум можно добавить до 10 фотографий.\n"
                . "После отправки фото нажмите кнопку <b>«👁 Предпросмотр»</b> или <b>«🚀 Опубликовать»</b>.";
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId);
            }
            $maxClient->sendMessage((string)$userId, $photoMsg, getMaxPhotoMenuKeyboard($adId));
            return;
        }

        // --- Предпросмотр объявления: preview_{id} ---
        if (str_starts_with($payload, 'preview_')) {
            $adId = (int)str_replace('preview_', '', $payload);
            $adInfo = $db->getAdInfo($adId);
            if (!$adInfo) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Черновик объявления не найден.");
                }
                $maxClient->sendMessage((string)$userId, "Черновик объявления не найден.", getMaxStartKeyboard());
                return;
            }
            if ((string)($adInfo['chat_id'] ?? '') !== (string)$userId) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "У вас нет прав на просмотр этого черновика.");
                }
                return;
            }
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId);
            }

            $previewText = "👁 <b>ПРЕДПРОСМОТР ОБЪЯВЛЕНИЯ:</b>\n\n" . formatChannelPost($adInfo);
            $photos = $db->getAdPhotos($adId);
            $photoAttachments = [];
            foreach ($photos as $p) {
                $photoAttachments[] = [
                    'type'    => 'image',
                    'payload' => [
                        'token' => $p['photo_id'],
                    ],
                ];
            }

            $maxClient->sendMessage((string)$userId, $previewText, [], $photoAttachments);
            $maxClient->sendMessage(
                (string)$userId,
                "Проверьте, всё ли верно. Если готово — нажмите <b>«🚀 Опубликовать»</b> для отправки на модерацию.",
                getMaxDraftMenuKeyboard($adId)
            );
            return;
        }

        // --- Удаление объявления: delete_{id} ---
        if (str_starts_with($payload, 'delete_')) {
            $adId = (int)str_replace('delete_', '', $payload);
            $adInfo = $db->getAdInfo($adId);

            // 1. Проверка существования и авторства
            if (!$adInfo || (string)($adInfo['chat_id'] ?? '') !== (string)$userId) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Объявление не найдено или у вас нет прав на его удаление.");
                }
                return;
            }

            // 2. Проверка статуса (удалять можно только черновик moder = 0, post = 0)
            $moder = (int)($adInfo['moder'] ?? 0);
            $post  = (int)($adInfo['post'] ?? 0);
            if ($moder !== 0 || $post !== 0) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Нельзя удалить объявление, которое уже отправлено на модерацию или опубликовано!");
                }
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, "⏳ <b>Объявление #{$adId} уже находится на модерации или опубликовано.</b>\nУдаление черновика невозможно.", []);
                }
                return;
            }

            // 3. Только если moder == 0 && post == 0 — выполняем фактическое удаление черновика:
            $db->deleteAd($adId);
            $db->clearUserCommand($userId);
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId, "Черновик объявления удален.");
            }
            if (!empty($msgId)) {
                $maxClient->editMessage($msgId, "🗑 <b>Черновик объявления #{$adId} удален.</b>", []);
            }
            $maxClient->sendMessage((string)$userId, "🗑 Объявление удалено.\nДля создания нового нажмите кнопку ниже 👇", getMaxStartKeyboard());
            return;
        }

        // --- Проверка статуса оплаты ЮKassa: check_pay_{id} ---
        if (str_starts_with($payload, 'check_pay_')) {
            $adId = (int)str_replace('check_pay_', '', $payload);
            $adInfo = $db->getAdInfo($adId);

            if (!$adInfo) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, 'Объявление не найдено.', true);
                }
                return;
            }

            // Если уже оплачено в базе
            if ((int)($adInfo['pay_status'] ?? 0) === 1) {
                $autoQueue = !defined('YOOKASSA_AUTO_QUEUE') || YOOKASSA_AUTO_QUEUE;
                $statusNotice = $autoQueue 
                    ? "Оно уже находится в очереди на публикацию." 
                    : "Оно передано администратору и будет опубликовано в ближайшее время.";
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, 'Оплата уже подтверждена!', false);
                }
                $maxClient->sendMessage((string)$userId, "✅ <b>Оплата за объявление #{$adId} подтверждена!</b>\n\n{$statusNotice}", getMaxStartKeyboard());
                return;
            }

            // Проверяем статус в ЮKassa
            $paymentId = $adInfo['yookassa_payment_id'] ?? '';
            $isPaid = false;

            if (!empty($paymentId)) {
                require_once __DIR__ . '/classes/YooKassaClient.php';
                $yooClient = new YooKassaClient();
                $verified = $yooClient->verifyPayment($paymentId);
                if ($verified && ($verified['status'] ?? '') === 'succeeded') {
                    $isPaid = true;
                }
            }

            if ($isPaid) {
                $db->setAdPaymentStatus($adId, 1, 'commercial_paid');
                $autoQueue = !defined('YOOKASSA_AUTO_QUEUE') || YOOKASSA_AUTO_QUEUE;

                if ($autoQueue) {
                    if (!$db->isInQueue($adId)) {
                        $db->addToQueue($adId);
                        $db->setAdModeration($adId, 1, 0);
                    }
                    if (!empty($callbackId)) {
                        $maxClient->sendAnswer($callbackId, 'Оплата успешно подтверждена!', false);
                    }
                    $maxClient->sendMessage(
                        (string)$userId,
                        "✅ <b>Оплата за объявление #{$adId} успешно получена!</b>\n\nОбъявление одобрено и передано в очередь на публикацию.",
                        getMaxStartKeyboard()
                    );
                } else {
                    // Режим ручной публикации админом: отправляем карточку админу с отметкой об оплате
                    $db->setAdModeration($adId, 1, 0);
                    if (!empty($callbackId)) {
                        $maxClient->sendAnswer($callbackId, 'Оплата успешно подтверждена!', false);
                    }
                    $maxClient->sendMessage(
                        (string)$userId,
                        "✅ <b>Оплата за объявление #{$adId} успешно получена!</b>\n\nОбъявление передано администратору и будет опубликовано в ближайшее время.",
                        getMaxStartKeyboard()
                    );

                    $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
                    if (!empty($adminUserId) && $adminUserId !== '0') {
                        $amountValue = (isset($verified['amount']['value']) && !empty($verified['amount']['value']))
                            ? $verified['amount']['value'] 
                            : (defined('AD_COMMERCIAL_PRICE') ? number_format(AD_COMMERCIAL_PRICE, 2, '.', '') : '50.00');

                        $adminMsg = "💰 <b>Получена оплата за коммерческое объявление #{$adId}!</b>\n\n"
                                  . "• Сумма: {$amountValue} ₽ (СБП/ЮKassa)\n"
                                  . "• ID платежа: <code>{$paymentId}</code>\n"
                                  . "• Автор: /reply_{$userId}\n"
                                  . "• Статус: Готово к публикации";
                        $maxClient->sendMessage($adminUserId, $adminMsg);

                        $photos = $db->getAdPhotos($adId);
                        $updatedAdInfo = $db->getAdInfo($adId) ?: $adInfo;
                        $adminText = formatAdminCardPost($updatedAdInfo, count($photos), 'moderation', null, null);
                        $adminAttachments = [];
                        foreach ($photos as $p) {
                            $adminAttachments[] = [
                                'type'    => 'image',
                                'payload' => [
                                    'token' => $p['photo_id'],
                                ],
                            ];
                        }
                        $hasAiError = (($updatedAdInfo['ai_verdict'] ?? '') === 'error');
                        $adminKeyboard = getMaxAdminCardKeyboard($adId, $updatedAdInfo['chat_id'] ?? $userId, $hasAiError, 1);

                        // Редактирование существующей карточки модерации администратора
                        $adminMid = $db->getAdminCardMessageId($adId);
                        if (!empty($adminMid)) {
                            $maxClient->editMessage($adminMid, $adminText, $adminKeyboard, $adminAttachments);
                        } else {
                            $res = $maxClient->sendMessage($adminUserId, $adminText, $adminKeyboard, $adminAttachments);
                            if (!empty($res['data']['message']['body']['mid'])) {
                                $mid = $res['data']['message']['body']['mid'];
                                $db->saveAdminCardMessageId($adId, $mid);
                            }
                        }
                    }
                }
            } else {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, 'Платеж пока не поступил.');
                }
                $payUrl = $adInfo['yookassa_payment_url'] ?? '';
                $keyboard = !empty($payUrl) ? getMaxPaymentKeyboard($payUrl, $adId) : null;
                $notPaidMsg = "⏳ <b>Оплата по объявлению #{$adId} пока не поступила.</b>\n\n"
                    . "Если вы уже совершили перевод через СБП, подождите 10–30 секунд для подтверждения банком и нажмите «🔄 Я оплатил (проверить)» снова.\n\n"
                    . "Если еще не оплатили — завершите оплату по кнопке ниже:";
                $maxClient->sendMessage((string)$userId, $notPaidMsg, $keyboard);
            }
            return;
        }

        // --- Отмена коммерческого объявления: cancel_ad_{id} ---
        if (str_starts_with($payload, 'cancel_ad_')) {
            $adId = (int)str_replace('cancel_ad_', '', $payload);
            $adInfo = $db->getAdInfo($adId);

            if ($adInfo) {
                // 1. Обновляем карточку администратора ДО физического удаления из базы
                $photos = $db->getAdPhotos($adId);
                $photoAttachments = [];
                foreach ($photos as $p) {
                    $photoAttachments[] = [
                        'type'    => 'image',
                        'payload' => [
                            'token' => $p['photo_id'],
                        ],
                    ];
                }

                $adminMid = $db->getAdminCardMessageId($adId);
                if (!empty($adminMid)) {
                    $adInfo['pay_type'] = 'commercial_cancelled';
                    $editedAdminText = formatAdminCardPost($adInfo, count($photos), 'cancelled', null, date('Y-m-d H:i:s'));
                    $maxClient->editMessage($adminMid, $editedAdminText, [], $photoAttachments);
                }
            }

            // 2. Удаляем объявление из БД и очищаем состояние пользователя
            $db->deleteAd($adId);
            $db->clearUserCommand($userId);

            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId, 'Объявление отменено.', false);
            }

            // Убираем кнопки оплаты из сообщения со счетом у пользователя
            if (!empty($msgId)) {
                $userCancelText = "❌ <b>Объявление #{$adId} отменено.</b>";
                $maxClient->editMessage($msgId, $userCancelText, []);
            }

            $maxClient->sendMessage((string)$userId, "❌ Объявление #{$adId} отменено.\nДля подачи нового нажмите кнопку ниже 👇", getMaxStartKeyboard());
            return;
        }

        // --- Публикация / Отправка на модерацию: publish_{id} или text_only_{id} ---
        if (str_starts_with($payload, 'publish_') || str_starts_with($payload, 'text_only_')) {
            $isTextOnly = str_starts_with($payload, 'text_only_');
            $adId = (int)str_replace(['publish_', 'text_only_'], '', $payload);
            $adInfo = $db->getAdInfo($adId);

            if (!$adInfo) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Черновик не найден.");
                }
                $maxClient->sendMessage((string)$userId, "Черновик не найден.", getMaxStartKeyboard());
                return;
            }

            // Проверка авторства
            if ((string)($adInfo['chat_id'] ?? '') !== (string)$userId) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "У вас нет прав на публикацию этого объявления.");
                }
                return;
            }

            // Защита от повторной отправки (Anti-Duplicate & State Guard)
            $moder = (int)($adInfo['moder'] ?? 0);
            $post  = (int)($adInfo['post'] ?? 0);

            // Если объявление уже не является черновиком (уже отправлено, опубликовано или отклонено)
            if ($moder !== 0 || $post !== 0) {
                if ($moder === 1 && $post === 0) {
                    $toast = "Объявление #{$adId} уже отправлено на модерацию!";
                    $editMsg = "⏳ <b>Объявление #{$adId} уже находится на модерации!</b>\nОжидайте проверки администратором.";
                } elseif ($moder === 1 && $post === 1) {
                    $toast = "Объявление #{$adId} уже опубликовано в канале!";
                    $editMsg = "✅ <b>Объявление #{$adId} уже опубликовано в канале!</b>";
                } elseif ($moder === 2) {
                    $toast = "Объявление #{$adId} отклонено модератором.";
                    $editMsg = "🚫 <b>Объявление #{$adId} отклонено модератором.</b>";
                } else {
                    $toast = "Объявление #{$adId} уже обработано.";
                    $editMsg = "ℹ️ <b>Объявление #{$adId} уже отправлено.</b>";
                }

                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, $toast);
                }
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $editMsg, []);
                }
                return;
            }

            // 1. Проверка контактов
            $contactCheck = validateAdContacts($adInfo['phone'] ?? null, $adInfo['username'] ?? null, $adInfo['text'] ?? null);
            if (!$contactCheck['success']) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Необходимо указать контакты.");
                }
                $maxClient->sendMessage((string)$userId, $contactCheck['message'], getMaxNoContactKeyboard($adId));
                return;
            }

            // 2. Проверка наличия фото
            $photos = $db->getAdPhotos($adId);
            if (empty($photos) && !$isTextOnly) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId);
                }
                $noPhotoMsg = "📸 В вашем объявлении нет фотографий!\n\nВы можете добавить фотографии через скрепку или опубликовать только текст.";
                $maxClient->sendMessage((string)$userId, $noPhotoMsg, getMaxNoPhotoKeyboard($adId));
                return;
            }

            // 3. Проверка доступности слота платного закрепления в канале
            $pinService = new PinnedPostService();
            $pinEnabled = defined('PIN_SLOT_ENABLED') && PIN_SLOT_ENABLED;
            $slotFree   = $pinEnabled && $pinService->isSlotAvailable($db);

            if ($slotFree) {
                $tariffs = $pinService->getTariffs();
                $channelNick = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';
                $pinChoiceText = "🎉 <b>Ваше объявление готово!</b>\n\n"
                    . "🌟 <b>Топ-место в канале прямо сейчас свободно!</b>\n"
                    . "Вы можете закрепить объявление в самом верху канала @{$channelNick}, чтобы его увидели все подписчики и покупатели:\n\n"
                    . "• <b>Бесплатно</b> — стандартная публикация в ленту после проверки\n"
                    . "• <b>Закреп на 6, 12 или 24 ч</b> — максимальный охват и приоритет в топе канала";

                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId);
                }
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $pinChoiceText, getMaxPinChoiceKeyboard($adId, $tariffs));
                } else {
                    $maxClient->sendMessage((string)$userId, $pinChoiceText, getMaxPinChoiceKeyboard($adId, $tariffs));
                }
                return;
            }

            // 4. Слот занят или отключен — перевод на бесплатную модерацию
            processFreeAdSubmission($adId, $userId, $db, $maxClient, $callbackId, $msgId);
            return;
        }

        // --- Выбор бесплатной публикации в меню закрепа: pin_select_free_{adId} ---
        if (str_starts_with($payload, 'pin_select_free_')) {
            $adId = (int)str_replace('pin_select_free_', '', $payload);

            // Мгновенный ответ и скрытие кнопок выбора закрепа
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId);
            }
            if (!empty($msgId)) {
                $maxClient->editMessage($msgId, "⏳ <b>Отправка объявления на модерацию...</b>\n\nПожалуйста, подождите...", []);
            }

            processFreeAdSubmission($adId, $userId, $db, $maxClient, null, $msgId);
            return;
        }

        // --- Выбор платного тарифа закрепа: pin_select_{adId}_{hours} (Защита от Race Condition + Vision + MCP) ---
        if (preg_match('/^pin_select_(\d+)_(\d+)$/', $payload, $pinMatches)) {
            $adId  = (int)$pinMatches[1];
            $hours = (int)$pinMatches[2];
            $adInfo = $db->getAdInfo($adId);

            if (!$adInfo) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
                }
                return;
            }

            // Защита авторства
            if ((string)($adInfo['chat_id'] ?? '') !== (string)$userId) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "У вас нет прав на это объявление.");
                }
                return;
            }

            // Защита от повторных кликов (Double-Click / Race Condition Guard)
            if (($adInfo['pay_type'] ?? '') === 'pin_checking') {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Объявление уже проверяется ИИ-агентом. Пожалуйста, подождите...", true);
                }
                return;
            }

            // Атомарный захват блокировки
            if (!$db->setPinChecking($adId)) {
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Запрос уже обрабатывается...", true);
                }
                return;
            }

            // Проверка слота закрепа
            $pinService = new PinnedPostService();
            if (!$pinService->isSlotAvailable($db)) {
                $db->resetPinChecking($adId);
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Слот закрепления только что был занят другим участником.", true);
                }
                $raceNotice = "⏳ <b>Слот закрепления прямо сейчас занят!</b>\n\n"
                    . "Другой пользователь только что забронировал топ-место в канале.\n"
                    . "Ваше объявление отправлено на стандартную бесплатную проверку администратору.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $raceNotice, getMaxStartKeyboard());
                } else {
                    $maxClient->sendMessage((string)$userId, $raceNotice, getMaxStartKeyboard());
                }
                processFreeAdSubmission($adId, $userId, $db, $maxClient, null, null);
                return;
            }

            // Мгновенный ответ MAX API и скрытие кнопок (Loading State)
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId);
            }

            $tariff = $pinService->getTariff($hours);
            $price = $tariff ? (float)$tariff['price'] : 100.00;
            $priceFmt = number_format($price, 0, '.', ' ');
            $channelNick = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';

            $loadingText = "⏳ <b>Проверка объявления и подготовка счета...</b>\n\n"
                . "• Выбранный тариф: <b>Закреп на {$hours} часов ({$priceFmt} ₽)</b> в топе @{$channelNick}\n"
                . "🤖 ИИ-агент безопасности проверяет объявление на соответствие правилам и формирует счет на оплату в ЮKassa.\n\n"
                . "<i>Пожалуйста, подождите несколько секунд...</i>";

            if (!empty($msgId)) {
                // ПЕРЕДАЧА ПУСТОГО МАССИВА КНОПОК [] СКРЫВАЕТ КНОПКИ В МЕССЕНДЖЕРЕ MAX
                $maxClient->editMessage($msgId, $loadingText, []);
            }

            // Сбор всех фотографий объявления для передачи в Vision LLM
            $photos = $db->getAdPhotos($adId);
            $photoUrls = array_values(array_filter(array_map(fn($p) => $p['photo_url'] ?? null, $photos)));

            require_once __DIR__ . '/classes/AiModerator.php';
            $aiModerator = new AiModerator();
            $mcpClient = new YooKassaMcpClient();

            try {
                $modRes = $aiModerator->moderateAndCreatePinnedPayment(
                    $adInfo['text'] ?? '',
                    $photoUrls,
                    $adId,
                    $hours,
                    $price,
                    $mcpClient,
                    $maxClient
                );
            } catch (\Throwable $e) {
                maxLog("[PIN Payment Error] adId={$adId}: " . $e->getMessage(), 'pins_error.log');
                $modRes = ['approved' => false, 'reason' => 'Временный сбой платежного сервиса'];
            }

            // Телеметрия в админ-чат MAX (отправляется при MCP_DEMO_TRACE_TO_ADMIN === true как при успехе, так и при отказе)
            if (defined('MCP_DEMO_TRACE_TO_ADMIN') && MCP_DEMO_TRACE_TO_ADMIN === true) {
                $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
                if (!empty($adminUserId) && $adminUserId !== '0' && !empty($modRes['trace_summary'])) {
                    try {
                        require_once __DIR__ . '/classes/McpDemoTracer.php';
                        $tracer = McpDemoTracer::getInstance();
                        $cardText = $tracer->formatTelemetryCard($modRes['trace_summary']);
                        $maxClient->sendMessage($adminUserId, $cardText);
                    } catch (\Throwable $e) {
                        maxLog("[MCP_DEMO_TRACE_ERROR] " . $e->getMessage(), 'mcp_error.log');
                    }
                }
            }

            // Если модератор безопасности отклонил объявление
            if (empty($modRes['approved'])) {
                $db->resetPinChecking($adId);
                $refuseReason = htmlspecialchars($modRes['reason'] ?? 'Нарушение правил безопасности');
                $failNotice = "🚫 <b>Платное закрепление недоступно:</b>\n\n"
                    . "• <b>Причина:</b> {$refuseReason}\n\n"
                    . "Пожалуйста, скорректируйте объявление согласно правилам.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $failNotice, getMaxStartKeyboard());
                } else {
                    $maxClient->sendMessage((string)$userId, $failNotice, getMaxStartKeyboard());
                }
                return;
            }

            $paymentId  = $modRes['payment_id'] ?? '';
            $confirmUrl = $modRes['confirmation_url'] ?? '';

            if (empty($paymentId) || empty($confirmUrl)) {
                $db->resetPinChecking($adId);
                $errNotice = "⚠️ <b>Не удалось сформировать счет на оплату.</b>\n\n"
                    . "Произошла ошибка связи с платежным шлюзом ЮKassa. Пожалуйста, попробуйте еще раз позже.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $errNotice, getMaxStartKeyboard());
                } else {
                    $maxClient->sendMessage((string)$userId, $errNotice, getMaxStartKeyboard());
                }
                return;
            }

            // Фиксация брони слота в БД
            $db->reservePinSlot($adId, $hours, $price, $paymentId, $confirmUrl);

            $payPrompt = "📌 <b>Закрепление объявления #{$adId} в топе канала</b>\n\n"
                . "• <b>Тариф:</b> Закреп на {$hours} часов в самом верху канала @{$channelNick}\n"
                . "• <b>Сумма к оплате:</b> {$priceFmt} ₽\n\n"
                . "Оплатите счет удобным способом (банковская карта, СБП и др.) по кнопке ниже:\n\n"
                . "⏳ <i>Бронь слота сохраняется за вами на 15 минут. Если оплата не поступит, бронь автоматически освободится для других участников.</i>";

            $payKeyboard = getMaxPinPaymentKeyboard($confirmUrl, $adId, $price);

            if (!empty($msgId)) {
                $maxClient->editMessage($msgId, $payPrompt, $payKeyboard);
            } else {
                $maxClient->sendMessage((string)$userId, $payPrompt, $payKeyboard);
            }
            return;
        }

        // --- Проверка статуса оплаты закрепа: check_pin_pay_{id} ---
        if (str_starts_with($payload, 'check_pin_pay_')) {
            $adId = (int)str_replace('check_pin_pay_', '', $payload);

            // 1. Мгновенный ответ MAX API — гасим спиннер кнопки
            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId);
            }

            $adInfo = $db->getAdInfo($adId);
            if (!$adInfo) {
                $maxClient->sendMessage((string)$userId, "⚠️ Объявление #{$adId} не найдено.");
                return;
            }

            // 2. Проверка авторства (только автор или администратор бота)
            $isOwner = ((string)($adInfo['chat_id'] ?? '') === (string)$userId);
            $adminUserIdVal = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
            $isAdmin = (!empty($adminUserIdVal) && $adminUserIdVal !== '0' && (string)$userId === $adminUserIdVal);

            if (!$isOwner && !$isAdmin) {
                $maxClient->sendMessage((string)$userId, "⚠️ Это не ваше объявление.");
                return;
            }

            // 3. Запрос статуса платежа
            $mcpPaymentId = !empty($adInfo['mcp_payment_id']) ? $adInfo['mcp_payment_id'] : ($adInfo['yookassa_payment_id'] ?? '');
            $mcpClient = new YooKassaMcpClient();
            $paymentData = !empty($mcpPaymentId) ? $mcpClient->getPayment($mcpPaymentId) : null;
            $payStatus = $paymentData['status'] ?? '';

            // Трейсинг проверки оплаты ЮKassa MCP (Шаг 5)
            if (!empty($mcpPaymentId)) {
                try {
                    require_once __DIR__ . '/classes/McpDemoTracer.php';
                    $tracer = McpDemoTracer::getInstance();
                    $mcpStats = $mcpClient->getLastRequestStats();
                    $httpCode = (int)($mcpStats['http_code'] ?? 200);
                    $durMs = (int)($mcpStats['duration_ms'] ?? 0);
                    $tracer->logPaymentVerify($adId, (string)$mcpPaymentId, $httpCode, $durMs, $payStatus ?: 'pending');

                    if (defined('MCP_DEMO_TRACE_TO_ADMIN') && MCP_DEMO_TRACE_TO_ADMIN === true) {
                        $adminTraceTarget = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
                        if (!empty($adminTraceTarget) && $adminTraceTarget !== '0') {
                            $verifyCard = $tracer->formatVerifyCard($adId, (string)$mcpPaymentId, $httpCode, $durMs, $payStatus ?: 'pending');
                            $maxClient->sendMessage($adminTraceTarget, $verifyCard);
                        }
                    }
                } catch (\Throwable $e) {
                    maxLog("[MCP_VERIFY_TRACE_ERROR] " . $e->getMessage(), 'mcp_error.log');
                }
            }

            // 4. Ветка УСПЕШНОЙ оплаты
            if ($payStatus === 'succeeded' || ($adInfo['pin_status'] ?? '') === 'paid') {
                $db->setPinPaid($adId);
                $db->setAdModeration($adId, 1, 0);

                $hours = (int)($adInfo['pin_duration_hours'] ?? 6);
                $successNotice = "✅ <b>Оплата за закреп объявления #{$adId} успешно получена!</b>\n\n"
                    . "Выбранный тариф: <b>{$hours} часов в топе канала</b>.\n"
                    . "Объявление передано администратору для публикации и закрепления в топе.";

                $editSuccess = false;
                if (!empty($msgId)) {
                    $editRes = $maxClient->editMessage($msgId, $successNotice, getMaxStartKeyboard());
                    $editSuccess = ($editRes && !empty($editRes['success']));
                }
                if (empty($msgId) || !$editSuccess) {
                    $maxClient->sendMessage((string)$userId, $successNotice, getMaxStartKeyboard());
                }

                // Уведомление администратору с кнопкой «Опубликовать и закрепить»
                $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
                if (!empty($adminUserId) && $adminUserId !== '0') {
                    $photos = $db->getAdPhotos($adId);
                    $updatedAd = $db->getAdInfo($adId) ?: $adInfo;
                    $adminText = formatAdminCardPost($updatedAd, count($photos), 'moderation', null, null);
                    $adminAttachments = [];
                    foreach ($photos as $p) {
                        $adminAttachments[] = [
                            'type'    => 'image',
                            'payload' => ['token' => $p['photo_id']],
                        ];
                    }
                    $adminKeyboard = getMaxAdminCardKeyboard($adId, $adInfo['chat_id'] ?? '', false, 1, 'paid');
                    $adminMid = $db->getAdminCardMessageId($adId);
                    if (!empty($adminMid)) {
                        $maxClient->editMessage($adminMid, $adminText, $adminKeyboard, $adminAttachments);
                    } else {
                        $res = $maxClient->sendMessage($adminUserId, $adminText, $adminKeyboard, $adminAttachments);
                        if (!empty($res['data']['message']['body']['mid'])) {
                            $db->saveAdminCardMessageId($adId, $res['data']['message']['body']['mid']);
                        }
                    }
                }
                return;
            }

            // 5. Ветка ИСТЕЧЕНИЯ БРОНИ (15 минут) и занятости слота
            $reservedAt = !empty($adInfo['pin_reserved_at']) ? strtotime($adInfo['pin_reserved_at']) : 0;
            $isExpired = (time() - $reservedAt) > 900; // 15 минут

            $pinService = new PinnedPostService();
            if ($isExpired && !$pinService->isSlotAvailable($db)) {
                $db->cancelPinReservation($adId);
                $expiredNotice = "⌛ <b>15 минут на оплату закрепа истекли.</b>\n\n"
                    . "Бронь слота была снята. Ваше объявление передано на стандартную бесплатную публикацию в ленту канала.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $expiredNotice, getMaxStartKeyboard());
                } else {
                    $maxClient->sendMessage((string)$userId, $expiredNotice, getMaxStartKeyboard());
                }
                processFreeAdSubmission($adId, $userId, $db, $maxClient, null, null);
                return;
            }

            // 6. Ветка ОЖИДАНИЯ ПЛАТЕЖА (pending / waiting_for_capture / банк обрабатывает платеж)
            $payUrl = $adInfo['mcp_payment_url'] ?? $adInfo['yookassa_payment_url'] ?? '';
            $hours = (int)($adInfo['pin_duration_hours'] ?? 6);
            $price = (float)($adInfo['pin_price'] ?? 100);
            $priceStr = number_format($price, 0, '.', ' ');
            $keyboard = !empty($payUrl) ? getMaxPinPaymentKeyboard($payUrl, $adId, $price) : null;

            $pendingNotice = "⏳ <b>Оплата за закреп объявления #{$adId} пока не поступила.</b>\n\n"
                . "Тариф: <b>{$hours} часов в топе ({$priceStr} ₽)</b>.\n\n"
                . "💡 <i>Если вы уже оплатили счет, подтверждение от банка и ЮKassa может занять от 10 до 30 секунд. Подождите немного и нажмите кнопку «🔄 Я оплатил (проверить)» снова.</i>\n\n"
                . "Если вы еще не завершили оплату — перейдите к платежу по кнопке ниже:";

            $maxClient->sendMessage((string)$userId, $pendingNotice, $keyboard);
            return;
        }

        // --- Отказ от платного закрепа: cancel_pin_{id} ---
        if (str_starts_with($payload, 'cancel_pin_')) {
            $adId = (int)str_replace('cancel_pin_', '', $payload);
            $adInfo = $db->getAdInfo($adId);
            if ($adInfo) {
                $db->cancelPinReservation($adId);
                if (!empty($callbackId)) {
                    $maxClient->sendAnswer($callbackId, "Закрепление отменено.");
                }
                $cancelNotice = "ℹ️ <b>Вы отказались от платного закрепления.</b>\n\n"
                    . "Объявление передано на стандартную бесплатную модерацию администратору.";
                if (!empty($msgId)) {
                    $maxClient->editMessage($msgId, $cancelNotice, getMaxStartKeyboard());
                } else {
                    $maxClient->sendMessage((string)$userId, $cancelNotice, getMaxStartKeyboard());
                }
                processFreeAdSubmission($adId, $userId, $db, $maxClient, null, null);
            }
            return;
        }

        // =========================================================================
        // Обработка действий администратора (Inline-кнопки модератора)
        // =========================================================================
        $adminUserIdVal = defined('MAX_ADMIN_USER_ID') ? (int)MAX_ADMIN_USER_ID : 0;
        $isAdminUser = ($adminUserIdVal === 0 || (int)$userId === $adminUserIdVal);

        $adminMsgId = $msgId;

        // --- Админ: Опубликовать и закрепить объявление в топе (cmd_pin_publish_{id}) ---
        if (str_starts_with($payload, 'cmd_pin_publish_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_pin_publish_', '', $payload);
            adminPublishAndPinAd($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Опубликовать пост сразу (cmd_post_{id} или admin_approve_{id}) ---
        if (str_starts_with($payload, 'cmd_post_') || str_starts_with($payload, 'admin_approve_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace(['cmd_post_', 'admin_approve_'], '', $payload);
            adminPublishAd($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Добавить пост в очередь (cmd_addlist_{id}) ---
        if (str_starts_with($payload, 'cmd_addlist_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_addlist_', '', $payload);
            adminAddToQueue($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Убрать пост из очереди (cmd_deletelist_{id}) ---
        if (str_starts_with($payload, 'cmd_deletelist_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_deletelist_', '', $payload);
            adminDeleteFromQueue($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Добавить все посты в очередь (cmd_addlistall) ---
        if ($payload === 'cmd_addlistall') {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            adminAddAllToQueue($maxClient, $db, $callbackId, (string)$userId);
            return;
        }

        // --- Админ: Отклонить / удалить пост (cmd_delete_{id} или admin_reject_{id}) ---
        if (str_starts_with($payload, 'cmd_delete_') || str_starts_with($payload, 'admin_reject_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace(['cmd_delete_', 'admin_reject_'], '', $payload);
            adminRejectAd($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Отправить счет на оплату коммерческого объявления (cmd_pay_{id}) ---
        if (str_starts_with($payload, 'cmd_pay_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_pay_', '', $payload);
            adminRequestCommercialPayment($adId, $maxClient, $db, $callbackId, $adminMsgId);
            return;
        }

        // --- Админ: Начать редактирование текста (cmd_edit_{id}) ---
        if (str_starts_with($payload, 'cmd_edit_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_edit_', '', $payload);
            adminStartEdit($adId, $userId, $maxClient, $db, $callbackId);
            return;
        }

        // --- Админ: Начать диалог с пользователем по User ID (cmd_reply_user_{id} или reply_user_{id}) ---
        if (str_starts_with($payload, 'cmd_reply_user_') || str_starts_with($payload, 'reply_user_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetUserId = str_replace(['cmd_reply_user_', 'reply_user_'], '', $payload);
            adminStartChatWithUser($targetUserId, $userId, $maxClient, $db, $callbackId);
            return;
        }

        // --- Админ: Начать диалог с автором объявления по Ad ID (cmd_reply_ad_{id}) ---
        if (str_starts_with($payload, 'cmd_reply_ad_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetAdId = (int)str_replace('cmd_reply_ad_', '', $payload);
            $adInfo = $db->getAdInfo($targetAdId);
            if ($adInfo && !empty($adInfo['chat_id'])) {
                adminStartChatWithUser($adInfo['chat_id'], $userId, $maxClient, $db, $callbackId, $targetAdId);
            } else {
                $maxClient->sendAnswer($callbackId, "Объявление #{$targetAdId} не найдено.");
            }
            return;
        }

        // --- Админ: Завершить диалог (cmd_stopchat_{id}) ---
        if (str_starts_with($payload, 'cmd_stopchat_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetUserId = str_replace('cmd_stopchat_', '', $payload);
            adminStopChat($userId, $targetUserId, $maxClient, $db, $callbackId, true);
            return;
        }

        // --- Админ: Отмена мастера рассылки (btn_bc_cancel) ---
        if ($payload === 'btn_bc_cancel') {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            adminCancelBroadcast($userId, null, $maxClient, $db, $callbackId);
            return;
        }

        // --- Админ: Отмена конкретной рассылки (btn_bc_cancel_{id}) ---
        if (str_starts_with($payload, 'btn_bc_cancel_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetBcId = (int)str_replace('btn_bc_cancel_', '', $payload);
            adminCancelBroadcast($userId, $targetBcId, $maxClient, $db, $callbackId);
            return;
        }

        // --- Админ: Пропуск медиа в рассылке (btn_bc_skip_{id}) ---
        if (str_starts_with($payload, 'btn_bc_skip_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetBcId = (int)str_replace('btn_bc_skip_', '', $payload);
            $maxClient->sendAnswer($callbackId);
            adminSetBroadcastMediaAndPreview($userId, $targetBcId, 'none', '', $maxClient, $db);
            return;
        }

        // --- Админ: Запуск рассылки (btn_bc_start_{id}) ---
        if (str_starts_with($payload, 'btn_bc_start_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $targetBcId = (int)str_replace('btn_bc_start_', '', $payload);
            adminLaunchBroadcast($userId, $targetBcId, $maxClient, $db, $callbackId);
            return;
        }

        // --- Пользователь: Завершить диалог с администратором (cmd_user_stopchat) ---
        if ($payload === 'cmd_user_stopchat') {
            $conv = $db->getActiveConversationByUser($userId);
            $adminTargetId = $conv['admin_id'] ?? (defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '');
            adminStopChat($adminTargetId, (string)$userId, $maxClient, $db, $callbackId, false);
            return;
        }

        // --- Админ: Повторить проверку ИИ (cmd_ai_retry_{id}) ---
        if (str_starts_with($payload, 'cmd_ai_retry_')) {
            if (!$isAdminUser) {
                $maxClient->sendAnswer($callbackId, "У вас нет прав администратора.");
                return;
            }
            $adId = (int)str_replace('cmd_ai_retry_', '', $payload);
            $adInfo = $db->getAdInfo($adId);
            if (!$adInfo) {
                $maxClient->sendAnswer($callbackId, "Объявление #{$adId} не найдено.");
                return;
            }

            if (!empty($callbackId)) {
                $maxClient->sendAnswer($callbackId, "🔄 Запущен повторный анализ ИИ...");
            }

            try {
                require_once __DIR__ . '/classes/AiModerator.php';
                $aiModerator = new AiModerator();
                $aiAnalysis = $aiModerator->analyzeAdText($adInfo['text'] ?? '', $adInfo['phone'] ?? null);

                if (!empty($aiAnalysis['success'])) {
                    $db->saveAiVerdict((int)$adId, $aiAnalysis['verdict'], $aiAnalysis['reason'] ?? null, $aiAnalysis['confidence'] ?? null);
                    $adInfo['ai_verdict']    = $aiAnalysis['verdict'];
                    $adInfo['ai_comment']    = $aiAnalysis['reason'] ?? null;
                    $adInfo['ai_confidence'] = $aiAnalysis['confidence'] ?? null;
                    $isStillError = false;
                } else {
                    $errReason = !empty($aiAnalysis['reason']) ? $aiAnalysis['reason'] : 'Ошибка проверки ИИ';
                    $db->saveAiVerdict((int)$adId, 'error', $errReason, 0.0);
                    $adInfo['ai_verdict']    = 'error';
                    $adInfo['ai_comment']    = $errReason;
                    $adInfo['ai_confidence'] = 0.0;
                    $isStillError = true;
                }
            } catch (\Throwable $e) {
                $errReason = $e->getMessage();
                maxLog("[AI Retry Exception] adId={$adId}: " . $errReason, 'ai_errors.log');
                $db->saveAiVerdict((int)$adId, 'error', $errReason, 0.0);
                $adInfo['ai_verdict']    = 'error';
                $adInfo['ai_comment']    = $errReason;
                $adInfo['ai_confidence'] = 0.0;
                $aiAnalysis = [
                    'success'    => false,
                    'verdict'    => 'error',
                    'reason'     => $errReason,
                    'confidence' => 0.0,
                ];
                $isStillError = true;
            }

            // Перерисовка карточки администратора
            $photos = $db->getAdPhotos($adId);
            $photoAttachments = [];
            foreach ($photos as $p) {
                $photoAttachments[] = [
                    'type'    => 'image',
                    'payload' => [
                        'token' => $p['photo_id'],
                    ],
                ];
            }
            $authorChatId = $adInfo['chat_id'] ?? '';
            $userStats = !empty($authorChatId) ? $db->getUserAdStats($authorChatId) : null;
            $newCardText = formatAdminCardPost($adInfo, count($photos), 'moderation', null, null, $aiAnalysis, $userStats);
            $payStatus = (int)($adInfo['pay_status'] ?? 0);
            $newKeyboard = getMaxAdminCardKeyboard($adId, $adInfo['chat_id'] ?? '', $isStillError, $payStatus);

            $adminMid = !empty($msgId) ? $msgId : $db->getAdminCardMessageId($adId);
            if (!empty($adminMid)) {
                $maxClient->editMessage($adminMid, $newCardText, $newKeyboard, $photoAttachments);
            }
            return;
        }

        return;
    }

    // =========================================================================
    // 2.5. События комментариев к постам канала (comment_created, comment_updated, comment_edited)
    // =========================================================================
    if ($updateType === 'comment_created' || $updateType === 'comment_updated' || $updateType === 'comment_edited') {
        handleGroupCommentModeration($update, $maxClient, $db);
        return;
    }

    if ($updateType === 'comment_removed') {
        return;
    }

    // =========================================================================
    // 3. Событие: Новое входящее текстовое или медиа-сообщение (message_created)
    // =========================================================================
    if ($updateType === 'message_created') {
        $message = $update['message'] ?? [];
        $sender = $message['sender'] ?? ($update['sender'] ?? []);
        $recipient = $message['recipient'] ?? ($update['recipient'] ?? []);
        $body = $message['body'] ?? ($message ?? []);

        $userId = $sender['user_id'] ?? ($update['user_id'] ?? null);
        $userName = $sender['name'] ?? ($update['user']['name'] ?? 'Пользователь');
        $userNick = $sender['username'] ?? ($update['user']['username'] ?? '');
        $chatId = $recipient['chat_id'] ?? ($update['chat_id'] ?? null);
        $chatType = $recipient['chat_type'] ?? '';
        $text = trim($body['text'] ?? ($message['text'] ?? ''));
        $payload = trim($body['payload'] ?? ($message['payload'] ?? ($update['payload'] ?? '')));
        $attachments = $body['attachments'] ?? ($message['attachments'] ?? []);

        // Проверка: сообщение из канала, чата обсуждений или ветки комментариев
        // В личных диалогах chat_type === 'dialog' (chat_id при этом положительный внутренний ID диалога).
        // В группах, каналах и ветках комментариев: chat_type !== 'dialog' (channel, chat, group, discussion)
        // либо chat_id отрицательный (напр. -216708...).
        $isDialog = ($chatType === 'dialog');
        $isGroupOrChannel = !$isDialog && (
            in_array($chatType, ['channel', 'chat', 'group', 'discussion'], true)
            || str_starts_with((string)$chatId, '-')
            || (defined('MAX_COMMENTS_CHAT_ID') && (string)MAX_COMMENTS_CHAT_ID !== '0' && (string)$chatId === (string)MAX_COMMENTS_CHAT_ID)
        );
        if ($isGroupOrChannel) {
            handleGroupCommentModeration($update, $maxClient, $db);
            return;
        }

        if (!$userId) {
            return;
        }

        // Регистрируем или обновляем пользователя в реестре аудитории бота
        $db->registerOrUpdateUser($userId, $userName, $userNick);

        maxLog(sprintf("[MESSAGE] userId=%s, text=%s", $userId, mb_substr($text, 0, 50)), 'bot.log');

        // Модерация входящих личных сообщений бота на ненормативную лексику и стоп-слова
        if (defined('COMMENTS_MODERATION_ENABLED') && COMMENTS_MODERATION_ENABLED && !empty($text)) {
            $mid = (string)($body['mid'] ?? ($message['mid'] ?? ($update['mid'] ?? ($update['message_id'] ?? ''))));
            $pmVerdict = CommentModerator::check($text);
            if (!empty($pmVerdict) && !empty($pmVerdict['is_forbidden'])) {
                if (!empty($mid)) {
                    $maxClient->deleteMessage($mid);
                }
                $badWord = htmlspecialchars($pmVerdict['matched_word'] ?? '', ENT_QUOTES, 'UTF-8');
                $warnMsg = "⚠️ <b>Сообщение заблокировано:</b> использование нецензурной лексики и запрещенных выражений («{$badWord}») запрещено правилами.";
                $maxClient->sendMessage((string)$userId, $warnMsg, getMaxStartKeyboard());
                return;
            }
        }

        // Проверяем текущее FSM-состояние пользователя
        $userCommand = $db->getUserCommand($userId);
        $draftId = $db->getDraftId($userId);

        $adminUserIdVal = defined('MAX_ADMIN_USER_ID') ? (int)MAX_ADMIN_USER_ID : 0;
        $isAdminUser = ($adminUserIdVal === 0 || (int)$userId === $adminUserIdVal);

        // =========================================================================
        // FSM: Режим создания массовой рассылки администратором (/broadcast)
        // =========================================================================
        if ($isAdminUser && $userCommand === '/broadcast') {
            adminHandleBroadcastText($userId, $text, $maxClient, $db);
            return;
        }

        // =========================================================================
        // FSM: Шаг выбора медиа для рассылки (/broadcast_media_{id})
        // =========================================================================
        if ($isAdminUser && preg_match('/^\/broadcast_media_(\d+)$/', $userCommand, $bcMatches)) {
            $bcId = (int)$bcMatches[1];
            adminHandleBroadcastMedia($userId, $bcId, $attachments, $text, $maxClient, $db);
            return;
        }

        // =========================================================================
        // FSM: Шаг готовности к запуску рассылки (/broadcast_ready_{id})
        // =========================================================================
        if ($isAdminUser && preg_match('/^\/broadcast_ready_(\d+)$/', $userCommand, $bcMatches)) {
            $bcId = (int)$bcMatches[1];
            if (preg_match('/^\/start(?:broad|borad|bora)cast(?:_?(\d+))?$/i', $text, $startMatches)) {
                $targetBcId = !empty($startMatches[1]) ? (int)$startMatches[1] : $bcId;
                adminLaunchBroadcast($userId, $targetBcId, $maxClient, $db);
                return;
            }
            if (preg_match('/^\/(?:stop|cancel)broadcast(?:_?(\d+))?$/i', $text, $stopMatches)) {
                $targetBcId = !empty($stopMatches[1]) ? (int)$stopMatches[1] : $bcId;
                adminCancelBroadcast($userId, $targetBcId, $maxClient, $db);
                return;
            }
            if ($text === '/stop' || $text === 'Отмена') {
                adminCancelBroadcast($userId, $bcId, $maxClient, $db);
                return;
            }

            // Напоминаем о статусе рассылки
            $maxClient->sendMessage((string)$userId, "Рассылка #{$bcId} ожидает запуска или отмены:", getMaxBroadcastReadyKeyboard($bcId));
            return;
        }

        // =========================================================================
        // FSM: Режим редактирования текста объявления администратором (/edit_{id})
        // =========================================================================
        if ($isAdminUser && preg_match('/^\/edit_(\d+)$/', $userCommand, $editMatches)) {
            $adId = (int)$editMatches[1];

            // Если пришел пустой текст
            if (empty($text)) {
                $maxClient->sendMessage((string)$userId, "Пожалуйста, отправьте сообщением новый текст для объявления #{$adId}.");
                return;
            }

            // 1. Нормализация текста и контактов
            $cleanText = FormChars($text);
            $newText = cat_phone($cleanText);

            // 2. Обновление текста объявления в БД
            $db->updateAdText($adId, $newText);

            // 3. Сброс FSM-состояния администратора
            $db->clearUserCommand($userId);

            // 4. Определение актуального статуса объявления для формирования карточки
            $updatedAdInfo = $db->getAdInfo($adId);
            $photos = $db->getAdPhotos($adId);
            $photoAttachments = [];
            foreach ($photos as $p) {
                $photoAttachments[] = [
                    'type'    => 'image',
                    'payload' => [
                        'token' => $p['photo_id'],
                    ],
                ];
            }

            $inQueue = $db->isInQueue($adId);
            $isPublished = ((int)($updatedAdInfo['post'] ?? 0) === 1);
            $isRejected = ((int)($updatedAdInfo['moder'] ?? 0) === 2);

            if ($isPublished) {
                $cardStatus = 'published';
                $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
                $cardKb = getMaxAdminFinishedCardKeyboard($channelName);
                $queuePos = null;
            } elseif ($inQueue) {
                $cardStatus = 'queue';
                $queuePos = $db->getQueuePosition($adId);
                $cardKb = getMaxAdminQueueCardKeyboard($adId);
            } elseif ($isRejected) {
                $cardStatus = 'rejected';
                $cardKb = [];
                $queuePos = null;
            } else {
                $cardStatus = 'moderation';
                $hasAiError = (($updatedAdInfo['ai_verdict'] ?? '') === 'error');
                $payStatus = (int)($updatedAdInfo['pay_status'] ?? 0);
                $cardKb = getMaxAdminCardKeyboard($adId, $updatedAdInfo['chat_id'] ?? '', $hasAiError, $payStatus);
                $queuePos = null;
            }

            // 5. Живое редактирование сообщения-карточки админа по message_id
            $adminMid = $db->getAdminCardMessageId($adId);
            if (!empty($adminMid)) {
                $editedText = formatAdminCardPost($updatedAdInfo, count($photos), $cardStatus, $queuePos);
                $maxClient->editMessage($adminMid, $editedText, $cardKb, $photoAttachments);
            }

            // 6. Подтверждение администратору
            $maxClient->sendMessage((string)$userId, "✅ <b>Текст объявления #{$adId} успешно обновлен!</b>");
            return;
        }

        // =========================================================================
        // FSM: Режим диалога администратора с пользователем (/admin_chat_input_ / /admin_chat_waiting_)
        // =========================================================================
        if ($isAdminUser && (
            preg_match('/^\/admin_chat_input_(.+)$/', $userCommand, $chatMatches) ||
            preg_match('/^\/admin_chat_waiting_(.+)$/', $userCommand, $chatMatches)
        )) {
            $targetUserId = $chatMatches[1];

            // Отмена / завершение диалога по команде
            if ($text === '/stopchat' || $text === '/stop' || $text === 'Отмена') {
                adminStopChat($userId, $targetUserId, $maxClient, $db, null, true);
                return;
            }

            if (empty($text)) {
                $maxClient->sendMessage((string)$userId, "Пожалуйста, отправьте текстовое сообщение для пользователя.", getMaxAdminChatKeyboard($targetUserId));
                return;
            }

            // Получаем или создаем сессию диалога
            $conv = $db->getActiveConversationByAdmin($userId);
            $convId = $conv ? (int)$conv['id'] : $db->startConversation($userId, $targetUserId);

            $db->logConversationMessage($convId, 'admin', $userId, $text);
            $db->updateConversationStatus($convId, 'waiting_user_reply');

            // Устанавливаем состояния FSM
            $db->setCommand($targetUserId, "/user_chat_reply_{$convId}");
            $db->setCommand($userId, "/admin_chat_waiting_{$targetUserId}");

            // Анонимная отправка пользователю от лица бота
            $userMsg = "🛡️ <b>Сообщение от Администратора барахолки:</b>\n"
                . "────────────────────────\n"
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "\n"
                . "────────────────────────\n\n"
                . "ℹ️ <i>Отправьте сообщение в ответ, чтобы ответить администратору.\nВ ответ принимается одно сообщение.</i>";
            $maxClient->sendMessage((string)$targetUserId, $userMsg, getMaxUserChatKeyboard());

            // Уведомление администратору
            $confirmMsg = "✅ <b>Сообщение отправлено пользователю <code>{$targetUserId}</code>!</b>\n\n"
                . "Бот ожидает ответа от пользователя.\n"
                . "Вы можете отправить дополнительное сообщение или завершить диалог командой /stopchat.";
            $maxClient->sendMessage((string)$userId, $confirmMsg, getMaxAdminChatKeyboard($targetUserId));
            return;
        }

        // =========================================================================
        // FSM: Режим ответа пользователя администратору (/user_chat_reply)
        // =========================================================================
        if (str_starts_with($userCommand, '/user_chat_reply')) {
            $conv = $db->getActiveConversationByUser($userId);
            $adminTargetId = $conv['admin_id'] ?? (defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '');

            // Отмена / завершение диалога пользователем
            if ($text === '/stopchat' || $text === '/stop' || $text === 'Отмена') {
                adminStopChat($adminTargetId, (string)$userId, $maxClient, $db, null, false);
                return;
            }

            if (empty($text)) {
                $maxClient->sendMessage((string)$userId, "Пожалуйста, отправьте текстовое сообщение для администратора.", getMaxUserChatKeyboard());
                return;
            }

            if ($conv) {
                $db->logConversationMessage((int)$conv['id'], 'user', $userId, $text);
                $db->updateConversationStatus((int)$conv['id'], 'active');
            }

            // Сбрасываем состояние пользователя (одно сообщение = один ответ, защита от флуда)
            $db->clearUserCommand($userId);

            // Доставка сообщения администратору
            $userAds = $db->getUserAds($userId, 1);
            $authorName = !empty($userAds[0]['firstname']) ? trim($userAds[0]['firstname'] . ' ' . ($userAds[0]['lastname'] ?? '')) : $userName;
            $authorNick = !empty($userAds[0]['username']) ? "@{$userAds[0]['username']}" : (!empty($userNick) ? "@{$userNick}" : "ID: {$userId}");

            $adminMsg = "💬 <b>Ответ от пользователя {$authorName} ({$authorNick}, ID: <code>{$userId}</code>):</b>\n"
                . "────────────────────────\n"
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "\n"
                . "────────────────────────\n\n"
                . "Вы можете написать следующее сообщение или завершить диалог командой /stopchat.";
            $maxClient->sendMessage((string)$adminTargetId, $adminMsg, getMaxAdminChatAfterReplyKeyboard($userId));

            // Подтверждение пользователю
            $userAck = "✅ <b>Ваш ответ передан администратору!</b>\n\nОжидайте ответа или вернитесь в главное меню кнопкой ниже.";
            $maxClient->sendMessage((string)$userId, $userAck, getMaxUserChatKeyboard());
            return;
        }

        // =========================================================================
        // Универсальная команда остановки диалога /stopchat
        // =========================================================================
        if ($text === '/stopchat') {
            if ($isAdminUser) {
                adminStopChat($userId, null, $maxClient, $db, null, true);
            } else {
                $conv = $db->getActiveConversationByUser($userId);
                $adminTargetId = $conv['admin_id'] ?? (defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '');
                adminStopChat($adminTargetId, (string)$userId, $maxClient, $db, null, false);
            }
            return;
        }

        // =========================================================================
        // Обработка текстовых команд администратора (/post, /addlist, /deletelist, /addlistall, /delete, /edit, /reply)
        // =========================================================================
        if ($isAdminUser) {
            // /reply_{userId} — Начать диалог с пользователем по его User ID
            if (preg_match('/^\/reply_(\d+)$/i', $text, $adminCmdMatches)) {
                $targetUserId = (string)$adminCmdMatches[1];
                adminStartChatWithUser($targetUserId, $userId, $maxClient, $db);
                return;
            }

            // /reply{adId} или /reply_{adId} — Начать диалог с автором объявления
            if (preg_match('/^\/reply(\d+)$/i', $text, $adminCmdMatches)) {
                $targetId = (int)$adminCmdMatches[1];
                $adInfo = $db->getAdInfo($targetId);
                if ($adInfo && !empty($adInfo['chat_id'])) {
                    adminStartChatWithUser($adInfo['chat_id'], $userId, $maxClient, $db, null, $targetId);
                } else {
                    adminStartChatWithUser((string)$targetId, $userId, $maxClient, $db);
                }
                return;
            }
            // /post{id} — Опубликовать сразу в канал
            if (preg_match('/^\/post(\d+)$/i', $text, $adminCmdMatches)) {
                $targetAdId = (int)$adminCmdMatches[1];
                adminPublishAd($targetAdId, $maxClient, $db);
                return;
            }

            // /addlist{id} — Добавить пост в очередь
            if (preg_match('/^\/addlist(\d+)$/i', $text, $adminCmdMatches)) {
                $targetAdId = (int)$adminCmdMatches[1];
                adminAddToQueue($targetAdId, $maxClient, $db);
                return;
            }

            // /deletelist{id} — Убрать пост из очереди
            if (preg_match('/^\/deletelist(\d+)$/i', $text, $adminCmdMatches)) {
                $targetAdId = (int)$adminCmdMatches[1];
                adminDeleteFromQueue($targetAdId, $maxClient, $db);
                return;
            }

            // /addlistall — Добавить все готовые посты в очередь
            if (preg_match('/^\/addlistall$/i', $text)) {
                adminAddAllToQueue($maxClient, $db, null, (string)$userId);
                return;
            }

            // /delete{id} — Отклонить / удалить объявление
            if (preg_match('/^\/delete(\d+)$/i', $text, $adminCmdMatches)) {
                $targetAdId = (int)$adminCmdMatches[1];
                adminRejectAd($targetAdId, $maxClient, $db);
                return;
            }

            // /edit{id} — Начать редактирование текста объявления
            if (preg_match('/^\/edit(\d+)$/i', $text, $adminCmdMatches)) {
                $targetAdId = (int)$adminCmdMatches[1];
                adminStartEdit($targetAdId, $userId, $maxClient, $db);
                return;
            }

            // /broadcast или /boradcast — Старт мастера массовой рассылки
            if ($text === '/broadcast' || $text === '/boradcast') {
                adminStartBroadcastWizard($userId, $maxClient, $db);
                return;
            }

            // /startbroadcast{id}, /startboracast{id}, /startbroadcast_{id} — Запуск рассылки
            if (preg_match('/^\/start(?:broad|borad|bora)cast_?(\d+)$/i', $text, $adminCmdMatches)) {
                $targetBcId = (int)$adminCmdMatches[1];
                adminLaunchBroadcast($userId, $targetBcId, $maxClient, $db);
                return;
            }

            // /stopbroadcast, /cancelbroadcast, /stopbroadcast_{id} — Остановка / отмена рассылки
            if (preg_match('/^\/(?:stop|cancel)broadcast(?:_?(\d+))?$/i', $text, $adminCmdMatches)) {
                $targetBcId = !empty($adminCmdMatches[1]) ? (int)$adminCmdMatches[1] : null;
                adminCancelBroadcast($userId, $targetBcId, $maxClient, $db);
                return;
            }

            // /mcp_trace [adId] — Хронология трейса ЮKassa MCP и ИИ-агента
            if (preg_match('/^\/mcp_trace(?:\s+(\d+))?$/i', trim($text), $traceMatches)) {
                $targetAdId = !empty($traceMatches[1]) ? (int)$traceMatches[1] : null;
                require_once __DIR__ . '/classes/McpDemoTracer.php';
                $tracer = McpDemoTracer::getInstance();

                if ($targetAdId === null) {
                    $targetAdId = $tracer->getLastAdId();
                }

                if ($targetAdId === null) {
                    $maxClient->sendMessage((string)$userId, "⚠️ В журнале <code>logs/mcp_demo_trace.jsonl</code> пока нет записей о закрепах.", getMaxStartKeyboard());
                    return;
                }

                $traces = $tracer->getTracesByAd($targetAdId);
                if (empty($traces)) {
                    $maxClient->sendMessage((string)$userId, "⚠️ Трейсов по объявлению #{$targetAdId} не найдено.", getMaxStartKeyboard());
                    return;
                }

                $report = "📊 <b>Хронология трейса ЮKassa MCP и Агента (#{$targetAdId})</b>\n\n";
                foreach ($traces as $t) {
                    $stepName = $t['step'] ?? '';
                    $timeStr = !empty($t['timestamp']) ? date('H:i:s', strtotime($t['timestamp'])) : '';
                    $d = $t['data'] ?? [];

                    switch ($stepName) {
                        case 'mcp_tools_discovery':
                            $src = htmlspecialchars((string)($d['source'] ?? 'cache'));
                            $cnt = (int)($d['total_tools_count'] ?? 0);
                            $passed = htmlspecialchars(implode(', ', $d['tools_passed_to_llm'] ?? []));
                            $report .= "• <code>[{$timeStr}]</code> 🛠 <b>Discovery:</b> {$src} ({$cnt} tools, в LLM: <code>{$passed}</code>)\n";
                            break;
                        case 'llm_agent_decision':
                            $dur = (int)($d['duration_ms'] ?? 0);
                            $fn = htmlspecialchars((string)($d['tool_call_name'] ?? 'нет'));
                            $photos = (int)($d['photos_count'] ?? 0);
                            $report .= "• <code>[{$timeStr}]</code> 🤖 <b>LLM Decision:</b> {$dur} мс, фото: {$photos}, tool: <code>{$fn}</code>\n";
                            break;
                        case 'mcp_rpc_request':
                            $method = htmlspecialchars((string)($d['method'] ?? 'tools/call'));
                            $tool = htmlspecialchars((string)($d['tool_name'] ?? ''));
                            $report .= "• <code>[{$timeStr}]</code> 📤 <b>RPC Request:</b> <code>{$method} -> {$tool}</code>\n";
                            break;
                        case 'mcp_rpc_response':
                            $code = (int)($d['http_code'] ?? 200);
                            $dur = (int)($d['duration_ms'] ?? 0);
                            $pid = (string)($d['payment_id'] ?? '');
                            $pidShort = htmlspecialchars($pid !== '' ? (mb_substr($pid, 0, 8) . '...') : 'нет');
                            $report .= "• <code>[{$timeStr}]</code> 📥 <b>RPC Response:</b> HTTP {$code} ({$dur} мс), ID: <code>{$pidShort}</code>\n";
                            break;
                        case 'mcp_payment_verify':
                            $status = htmlspecialchars((string)($d['status'] ?? 'pending'));
                            $dur = (int)($d['duration_ms'] ?? 0);
                            $badge = $status === 'succeeded' ? '✅' : '⏳';
                            $report .= "• <code>[{$timeStr}]</code> 🔍 <b>Verify:</b> {$badge} {$status} ({$dur} мс)\n";
                            break;
                    }
                }

                $report .= "\n📁 Лог-файл: <code>logs/mcp_demo_trace.jsonl</code>";
                $maxClient->sendMessage((string)$userId, $report, getMaxStartKeyboard());
                return;
            }

            // /mcp_refresh — Принудительное обновление кэша схем ЮKassa MCP
            if (trim($text) === '/mcp_refresh') {
                $mcpClient = new YooKassaMcpClient();
                $startTs = microtime(true);
                $tools = $mcpClient->getTools(true);
                $durationMs = (int)round((microtime(true) - $startTs) * 1000);
                $toolsCount = count($tools);
                $disc = $mcpClient->getLastDiscoveryInfo();
                $srcLabel = htmlspecialchars((string)($disc['source'] ?? 'live_rpc'));

                $msg = "🔄 <b>Обновление схемы инструментов ЮKassa MCP</b>\n\n"
                    . "• <b>Endpoint:</b> <code>https://mcp.yookassa.ru</code>\n"
                    . "• <b>Метод:</b> JSON-RPC 2.0 <code>tools/list</code> (источник: <code>{$srcLabel}</code>)\n"
                    . "• <b>Время ответа:</b> <b>{$durationMs} мс</b>\n"
                    . "• <b>Получено инструментов:</b> <b>{$toolsCount}</b>\n"
                    . "• <b>Кэш обновлен:</b> <code>cache/yookassa_mcp_tools.json</code>\n\n"
                    . "📋 <b>Список инструментов MCP:</b>\n";

                $i = 1;
                foreach ($tools as $t) {
                    $name = htmlspecialchars((string)($t['name'] ?? 'unknown'));
                    $desc = htmlspecialchars((string)($t['description'] ?? ''));
                    $descShort = mb_substr($desc, 0, 70) . (mb_strlen($desc) > 70 ? '...' : '');
                    $msg .= "{$i}. <code>{$name}</code> — {$descShort}\n";
                    $i++;
                }

                $maxClient->sendMessage((string)$userId, $msg, getMaxStartKeyboard());
                return;
            }

            // /unpin или /pin_reset — Мгновенное снятие текущего закрепа и сброс слота (для демо)
            if (preg_match('/^\/(?:unpin|pin_reset)$/i', trim($text))) {
                $pinService = new PinnedPostService();
                $resetStats = $pinService->resetPinSlot($maxClient, $db);
                $resetCount = (int)($resetStats['reset_count'] ?? 0);

                $msg = "✅ <b>Слот закрепа освобождён</b> (сброшено записей: <b>{$resetCount}</b>). Можно запускать новую демонстрацию!";
                $maxClient->sendMessage((string)$userId, $msg, getMaxStartKeyboard());
                return;
            }
        }

        // --- Диагностическая команда: /debug или /status ---
        if ($text === '/debug' || $text === '/status') {
            $isDbOk = $db->isConnected();
            $dbName = defined('DB_NAME') ? DB_NAME : 'не задано';
            $dbHost = defined('DB_HOST') ? DB_HOST : 'localhost';
            $todayCount = $db->countTodayAds($userId);
            $dailyLimit = getAdDailyLimit();
            $limitStatsLine = $dailyLimit > 0
                ? "📊 <b>Подано объявлений сегодня:</b> {$todayCount} из {$dailyLimit}\n\n"
                : "📊 <b>Подано объявлений сегодня:</b> {$todayCount} (без лимита)\n\n";
            $channelId = defined('MAX_CHANNEL_CHAT_ID') ? MAX_CHANNEL_CHAT_ID : 'не задан';
            $adminId = defined('MAX_ADMIN_USER_ID') ? MAX_ADMIN_USER_ID : 'не задан';

            $lastDbErr = $db->getLastError();
            $dbStatusText = $isDbOk 
                ? "✅ Подключена (хост: {$dbHost}, база: <code>{$dbName}</code>)" 
                : "❌ <b>ОШИБКА ПОДКЛЮЧЕНИЯ К БД:</b> " . htmlspecialchars($lastDbErr) . "\n<i>Проверьте config.php и права пользователя MySQL.</i>";

            $debugMsg = "🛠 <b>Диагностика бота MAX:</b>\n\n"
                . "🗄 <b>База данных:</b> {$dbStatusText}\n\n"
                . "👤 <b>Ваш User ID:</b> <code>{$userId}</code>\n"
                . "👑 <b>Admin ID в config:</b> <code>{$adminId}</code>\n"
                . "📢 <b>Channel ID в config:</b> <code>{$channelId}</code>\n"
                . "⚙️ <b>Текущее FSM-состояние:</b> <code>" . ($userCommand ?: 'нет (главное меню)') . "</code>\n"
                . "📝 <b>ID черновика в БД:</b> <code>" . ($draftId ?: 'нет') . "</code>\n"
                . $limitStatsLine
                . "💡 <i>Для начала подачи объявления нажмите кнопку ниже или отправьте фразу «Подать объявление».</i>";

            $maxClient->sendMessage((string)$userId, $debugMsg, getMaxStartKeyboard());
            return;
        }

        // --- Системная команда: /id или /myid ---
        if ($text === '/id' || $text === '/myid') {
            $idText = "🆔 <b>Ваш уникальный идентификатор в MAX:</b> <code>{$userId}</code>\n"
                . "👤 Имя: " . htmlspecialchars($userName) . "\n"
                . (!empty($userNick) ? "🔗 Никнейм: @{$userNick}\n" : "");
            $maxClient->sendMessage((string)$userId, $idText, getMaxStartKeyboard());
            return;
        }

        // --- Текстовые триггеры запуска подачи объявления ---
        $cleanLower = mb_strtolower($text);
        if (
            $cleanLower === 'подать объявление' ||
            $cleanLower === 'предложить объявление' ||
            $cleanLower === 'создать объявление' ||
            $cleanLower === '📝 подать объявление' ||
            $cleanLower === 'подать' ||
            $text === '/new' ||
            $text === '/add'
        ) {
            if (isAdDailyLimitExceeded($userId, $maxClient, $db)) {
                return;
            }

            $db->setCommand($userId, '/adds');
            $prompt = "📝 <b>Шаг 1: Текст объявления</b>\n\n"
                . "Наберите на клавиатуре <b>ТОЛЬКО ТЕКСТ</b> вашего объявления.\n"
                . "Укажите название товара, подробное описание, цену и контактный телефон.\n\n"
                . "<i>Пример:</i>\n"
                . "Продается диван раскладной в отличном состоянии.\n"
                . "Цена: 5000 руб.\n"
                . "Тел: 89991234567\n\n"
                . "📷 <i>Фотографии можно будет прикрепить следующим шагом!</i>";
            $maxClient->sendMessage((string)$userId, $prompt, getMaxCancelKeyboard('btn_cancel'));
            return;
        }

        // --- Диплинк: Переход покупателя к контакту продавца по ссылке из канала (/start author_{id}) ---
        if (preg_match('/^\/start(?:[\s_]+|\?start=)author_(\d+)/i', $text, $startMatches)) {
            $adId = (int)$startMatches[1];
            $adInfo = $db->getAdInfo($adId);

            if (!$adInfo) {
                $maxClient->sendMessage(
                    (string)$userId,
                    "⚠️ <b>Объявление #{$adId} не найдено или было удалено.</b>",
                    getMaxStartKeyboard()
                );
                return;
            }

            $authorId = (string)($adInfo['chat_id'] ?? '');
            $authorNick = trim($adInfo['username'] ?? '', '@ ');

            // Если пользователь кликнул ссылку на свое собственное объявление
            if ((string)$userId === $authorId) {
                $maxClient->sendMessage(
                    (string)$userId,
                    "ℹ️ <b>Это ваше собственное объявление (#{$adId}).</b>\n\nВы являетесь его автором.",
                    getMaxStartKeyboard()
                );
                return;
            }

            $contactTitle = "Продавец (#{$adId})";
            $replyMsg = "👤 <b>Контакт продавца по объявлению #{$adId}</b>\n\n"
                . "Нажмите на карточку контакта ниже, чтобы перейти в личный диалог с продавцом и написать ему напрямую в MAX:\n"
                . "<i>(Добавлять номер телефона в записную книжку не требуется)</i>";

            $contactKeyboard = [];
            if (!empty($authorNick)) {
                $contactKeyboard[] = [
                    [
                        'type' => 'link',
                        'text' => '💬 Написать @' . $authorNick,
                        'url'  => 'https://max.ru/' . $authorNick,
                    ]
                ];
            }
            $contactKeyboard[] = [
                [
                    'type'    => 'callback',
                    'text'    => '⬅️ Главное меню',
                    'payload' => 'btn_cancel',
                ]
            ];

            // Отправляем карточку контакта продавца через нативный contact_id
            $maxClient->sendContact((string)$userId, $replyMsg, $authorId, $contactTitle, $contactKeyboard);
            return;
        }

        // --- Диплинк: Переход пользователя к контакту администратора (/start admin) ---
        if (preg_match('/^\/start(?:[\s_]+|\?start=)admin\b/i', $text) || $payload === 'admin') {
            sendAdminContact($maxClient, $userId);
            return;
        }

        // --- Команда /start ---
        if ($text === '/start' || str_starts_with($text, '/start')) {
            $db->clearUserCommand($userId);

            $dailyLimit = getAdDailyLimit();
            $todayAds = $dailyLimit > 0 ? $db->countTodayAds($userId) : 0;
            if ($dailyLimit > 0 && $todayAds >= $dailyLimit) {
                $welcomeText = "👋 Здравствуйте, <b>" . htmlspecialchars($userName) . "</b>!\n\n"
                    . "⚠️ <b>Вы уже отправили {$dailyLimit} объявлений сегодня.</b>\n"
                    . "Суточный лимит сбросится в 00:00.\n\n"
                    . "Вы можете ознакомиться с правилами барахолки или просмотреть ваши объявления:";
            } else {
                $welcomeText = "👋 Здравствуйте, <b>" . htmlspecialchars($userName) . "</b>!\n\n"
                    . "Добро пожаловать в <b>Барахолку MAX</b>!\n\n"
                    . "Здесь вы можете легко и быстро продать или купить вещи в нашем канале.\n\n"
                    . "Выберите действие в меню ниже 👇";
            }

            $maxClient->sendMessage((string)$userId, $welcomeText, getMaxStartKeyboard());
            return;
        }

        // --- Команда /stop или сброс ---
        if ($text === '/stop' || $text === 'Отмена' || $text === 'Начать сначала') {
            if ($draftId) {
                $db->deleteAd($draftId);
            }
            $db->clearUserCommand($userId);
            $maxClient->sendMessage((string)$userId, "Действие отменено. Вы вернулись в главное меню.", getMaxStartKeyboard());
            return;
        }

        // --- Команда /help или Правила ---
        if ($text === '/help' || $text === 'Правила') {
            $adminLink = getMaxAdminDeepLink();
            $rulesText = getRulesMessageText($adminLink);
            $maxClient->sendMessage((string)$userId, $rulesText, getMaxRulesKeyboard());
            return;
        }

        // --- FSM Шаг: Ввод текста объявления (/adds) ---
        if ($userCommand === '/adds') {
            // Если пользователь прислал фото вместо текста
            $hasPhotoAttachment = false;
            foreach ($attachments as $att) {
                if (($att['type'] ?? '') === 'image') {
                    $hasPhotoAttachment = true;
                    break;
                }
            }
            if ($hasPhotoAttachment && empty($text)) {
                $maxClient->sendMessage(
                    (string)$userId,
                    "⚠️ Сначала наберите на клавиатуре <b>ТОЛЬКО ТЕКСТ</b> объявления!\nФотографии вы сможете добавить на следующем шаге.",
                    getMaxCancelKeyboard('btn_cancel')
                );
                return;
            }

            if (empty($text)) {
                $maxClient->sendMessage(
                    (string)$userId,
                    "Пожалуйста, отправьте текстовое описание вашего товара, цену и контакты.",
                    getMaxCancelKeyboard('btn_cancel')
                );
                return;
            }

            // Извлекаем и нормализуем телефон
            $phone = get_phone($text) ?? '';
            $cleanText = FormChars($text);
            $normalizedText = cat_phone($cleanText);

            // Обогащаем профиль пользователя телефоном из поданного объявления
            if (!empty($phone)) {
                $db->registerOrUpdateUser($userId, $userName, $userNick, $phone);
            }

            if (mb_strlen($normalizedText) > 970) {
                $maxClient->sendMessage(
                    (string)$userId,
                    "⚠️ Текст вашего объявления слишком длинный (" . mb_strlen($normalizedText) . " симв.).\nМаксимальная длина — 970 символов. Пожалуйста, сократите текст и отправьте снова.",
                    getMaxCancelKeyboard('btn_cancel')
                );
                return;
            }

            // Создаем объявление в БД с нормализованным текстом
            $newDraftId = $db->createAd($userId, $userNick, $userName, '', $phone, $normalizedText);
            if (!$newDraftId) {
                $maxClient->sendMessage((string)$userId, "Произошла ошибка при сохранении объявления. Попробуйте еще раз: /start");
                return;
            }

            // Переводим пользователя в состояние /stepone
            $db->setCommand($userId, '/stepone');

            $stepOneText = "✅ <b>Текст объявления успешно сохранен!</b>\n\n"
                . "<b>Шаг 2:</b> Выберите следующее действие:\n"
                . "• <b>«📷 Добавить фото»</b> — прикрепить фотографии товара (до 10 шт.)\n"
                . "• <b>«👁 Предпросмотр»</b> — посмотреть, как объявление выглядит в посте\n"
                . "• <b>«🚀 Опубликовать»</b> — отправить на модерацию и публикацию в канал";

            $maxClient->sendMessage((string)$userId, $stepOneText, getMaxDraftMenuKeyboard((int)$newDraftId));
            return;
        }

        // --- FSM Шаг: Загрузка фотографий (/addphoto) ---
        if ($userCommand === '/addphoto') {
            if (!$draftId) {
                $db->clearUserCommand($userId);
                $maxClient->sendMessage((string)$userId, "Черновик объявления не найден. Начните сначала: /start", getMaxStartKeyboard());
                return;
            }

            // Ищем прикрепленные изображения во вложениях
            $savedPhotosCount = 0;
            foreach ($attachments as $att) {
                if (($att['type'] ?? '') === 'image') {
                    $token = $att['payload']['token'] ?? $att['payload']['url'] ?? null;
                    $photoUrl = $att['payload']['url'] ?? null;
                    if ($token) {
                        $currentCount = $db->countAdPhotos($draftId);
                        if ($currentCount < 10) {
                            $db->addAdPhoto($draftId, $token, $photoUrl);
                            $savedPhotosCount++;
                        }
                    }
                }
            }

            if ($savedPhotosCount > 0) {
                $totalCount = $db->countAdPhotos($draftId);
                $replyMsg = "📸 Фотографии успешно добавлены! Всего загружено: <b>{$totalCount} из 10</b>.\n\n"
                    . "Вы можете отправить еще фото через скрепку или перейти к предпросмотру и публикации:";
                $maxClient->sendMessage((string)$userId, $replyMsg, getMaxPhotoMenuKeyboard($draftId));
                return;
            }

            // Если пришел текст вместо фото в режиме загрузки фото
            $maxClient->sendMessage(
                (string)$userId,
                "Прикрепите фотографию через <b>иконку скрепки</b> или используйте кнопки внизу 👇",
                getMaxPhotoMenuKeyboard($draftId)
            );
            return;
        }

        // --- Пользователь вне состояний отправил текст ---
        $defaultMsg = "Я вас не понял. Для создания объявления или просмотра меню нажмите кнопку ниже 👇";
        $maxClient->sendMessage((string)$userId, $defaultMsg, getMaxStartKeyboard());
        return;
    }

    // Логирование неизвестных событий
    maxLog("[UPDATE] Необработанное событие: " . json_encode($update, JSON_UNESCAPED_UNICODE), 'bot.log');
}
