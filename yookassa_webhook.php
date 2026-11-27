<?php
/**
 * yookassa_webhook.php — Обработчик входящих Webhook-уведомлений от сервиса ЮKassa
 * 
 * 1. Принимает POST-запрос с JSON от ЮKassa.
 * 2. Фильтрует событие payment.succeeded.
 * 3. Выполняет обязательную прямую верификацию платежа через YooKassaClient::verifyPayment() для защиты от подделки.
 * 4. Обновляет статус объявления в базе данных (pay_status = 1, pay_type = 'commercial_paid').
 * 5. Добавляет объявление в очередь публикации и уведомляет автора в MAX.
 * 6. Возвращает HTTP 200 OK.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/config.php')
        ? __DIR__ . '/config.php'
        : __DIR__ . '/config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/classes/Db.php';
require_once __DIR__ . '/classes/MaxApiClient.php';
require_once __DIR__ . '/classes/YooKassaClient.php';
require_once __DIR__ . '/classes/YooKassaMcpClient.php';
require_once __DIR__ . '/classes/PinnedPostService.php';
require_once __DIR__ . '/func.lib.php';
require_once __DIR__ . '/keyboard.php';

/**
 * Логирование событий webhook в logs/yookassa.log
 */
function logYookassaWebhook(string $event, array $data = []): void {
    $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/logs/';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    $logFile = $logDir . 'yookassa.log';
    $entry = [
        'ts'    => date('Y-m-d H:i:s'),
        'event' => $event,
        'data'  => $data,
    ];
    @file_put_contents($logFile, json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
}

// 1. Получение тела запроса
$body = file_get_contents('php://input');

if (empty($body)) {
    logYookassaWebhook('empty_body', ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
    http_response_code(400);
    echo "Bad Request: Empty body";
    exit;
}

// 2. Декодирование JSON
$data = json_decode($body, true);
if (!is_array($data)) {
    logYookassaWebhook('invalid_json', ['body' => substr($body, 0, 500)]);
    http_response_code(400);
    echo "Bad Request: Invalid JSON";
    exit;
}

$event = $data['event'] ?? '';
logYookassaWebhook('webhook_received', ['event' => $event]);

// 3. Обрабатываем только успешную оплату (payment.succeeded)
if ($event !== 'payment.succeeded') {
    logYookassaWebhook('ignored_event', ['event' => $event]);
    http_response_code(200);
    echo "OK";
    exit;
}

// 4. Извлечение объекта платежа
$payment   = $data['object'] ?? [];
$paymentId = $payment['id'] ?? '';
$status    = $payment['status'] ?? '';
$metadata  = $payment['metadata'] ?? [];
$adId      = (int)($metadata['ad_id'] ?? 0);
$chatId    = (string)($metadata['chat_id'] ?? '');

$db = Db::getInstance();

// Если metadata не передана, пытаемся найти объявление по yookassa_payment_id или mcp_payment_id в БД
if ($adId <= 0 && !empty($paymentId)) {
    $foundAd = $db->getAdByYookassaPaymentId($paymentId) ?: $db->getAdByMcpPaymentId($paymentId);
    if ($foundAd) {
        $adId   = (int)$foundAd['id'];
        $chatId = (string)$foundAd['chat_id'];
    }
}

logYookassaWebhook('payment_processing', [
    'payment_id' => $paymentId,
    'status'     => $status,
    'ad_id'      => $adId,
    'chat_id'    => $chatId,
]);

if (empty($paymentId) || $adId <= 0) {
    logYookassaWebhook('missing_payment_or_ad_id', [
        'payment_id' => $paymentId,
        'ad_id'      => $adId,
    ]);
    http_response_code(200);
    echo "OK";
    exit;
}

$adInfo = $db->getAdInfo($adId);
$isPinPayment = false;
if ($adInfo && (($adInfo['pin_status'] ?? '') === 'pending_payment' || ($adInfo['pay_type'] ?? '') === 'pin_pending' || !empty($adInfo['mcp_payment_id']))) {
    $isPinPayment = true;
}

// 5. Обязательная прямая верификация через API ЮKassa для защиты от подделки запросов
$verified = null;
if ($isPinPayment) {
    // Для MCP-платежей пробуем верификацию через MCP tools/call get_payment
    $mcpClient = new YooKassaMcpClient();
    $mcpPayment = $mcpClient->getPayment($paymentId);
    if (!empty($mcpPayment) && ($mcpPayment['status'] ?? '') === 'succeeded') {
        $verified = $mcpPayment;
    }
}

if ($verified === null) {
    $yooClient = new YooKassaClient();
    $verified = $yooClient->verifyPayment($paymentId);
}

if (!$verified || ($verified['status'] ?? '') !== 'succeeded') {
    logYookassaWebhook('verification_failed', [
        'payment_id' => $paymentId,
        'verified'   => $verified,
    ]);
    http_response_code(200);
    echo "OK";
    exit;
}

// 6. Разделение бизнес-логики: Платный закреп vs Обычное коммерческое объявление
if ($isPinPayment) {
    // 6.1. Успешная оплата платного закрепа
    $db->setPinPaid($adId);
    $db->setAdModeration($adId, 1, 0); // Одобрено для публикации администратором

    logYookassaWebhook('pin_payment_success', [
        'ad_id'      => $adId,
        'payment_id' => $paymentId,
    ]);

    $maxClient = new MaxApiClient();

    // Уведомление автору объявления
    if (!empty($chatId)) {
        $hours = (int)($adInfo['pin_duration_hours'] ?? 6);
        $userMsg = "✅ <b>Оплата за закреп объявления #{$adId} успешно получена!</b>\n\n"
                 . "Выбранный тариф: <b>Закреп на {$hours} часов</b> в топе канала.\n"
                 . "Объявление передано администратору для публикации в топе канала.";
        $keyboard = function_exists('getMaxStartKeyboard') ? getMaxStartKeyboard() : null;
        $maxClient->sendMessage($chatId, $userMsg, $keyboard);
    }

    // Уведомление администратору с кнопкой «Опубликовать и закрепить»
    $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
    if (!empty($adminUserId) && $adminUserId !== '0') {
        $hours = (int)($adInfo['pin_duration_hours'] ?? 6);
        $price = $adInfo['pin_price'] ?? (defined('PIN_TARIFF_6H_PRICE') ? PIN_TARIFF_6H_PRICE : 100);
        $priceFmt = number_format((float)$price, 0, '.', ' ');

        // 1. Информационное уведомление администратору
        $adminMsg = "💰 <b>Получена оплата за закреп объявления #{$adId}!</b>\n\n"
                  . "• Тариф: {$hours} часов ({$priceFmt} ₽, ЮKassa MCP)\n"
                  . "• ID платежа: <code>{$paymentId}</code>\n"
                  . "• Автор: /reply_{$chatId}\n"
                  . "• Статус: Ожидает закрепления в топе";
        $maxClient->sendMessage($adminUserId, $adminMsg);

        // 2. Интерактивная карточка администратора с кнопкой cmd_pin_publish_{adId}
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
        $adminKeyboard = getMaxAdminCardKeyboard($adId, $chatId, $hasAiError, 1, 'paid');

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

    http_response_code(200);
    echo "OK";
    exit;
}

// 6.2. Стандартная обработка коммерческого объявления
$db->setAdPaymentStatus($adId, 1, 'commercial_paid');

$autoQueue = !defined('YOOKASSA_AUTO_QUEUE') || YOOKASSA_AUTO_QUEUE;
$adInfo = $db->getAdInfo($adId);

if ($autoQueue) {
    // Режим А: Автоматическое добавление в очередь на публикацию
    if ($adInfo && (int)$adInfo['post'] === 0) {
        if (!$db->isInQueue($adId)) {
            $db->addToQueue($adId);
            $db->setAdModeration($adId, 1, 0); // Одобрено для публикации
            logYookassaWebhook('added_to_queue', ['ad_id' => $adId]);
        }
    }
} else {
    // Режим Б: Ручной режим админа (оплачено, но карточка отправляется админу на ручную публикацию)
    $db->setAdModeration($adId, 1, 0); // Статус: на модерации / готово к решению админа
    logYookassaWebhook('manual_admin_moderation', ['ad_id' => $adId]);
}

logYookassaWebhook('payment_success_saved', [
    'ad_id'      => $adId,
    'payment_id' => $paymentId,
]);

// 7. Отправка уведомления пользователю в MAX
$maxClient = new MaxApiClient();

if (!empty($chatId)) {
    if ($autoQueue) {
        $userMsg = "✅ <b>Оплата за объявление #{$adId} успешно получена!</b>\n\n"
                 . "Ваше объявление передано на публикацию в канал барахолки.";
    } else {
        $userMsg = "✅ <b>Оплата за объявление #{$adId} успешно получена!</b>\n\n"
                 . "Ваше объявление передано администратору и будет опубликовано в ближайшее время.";
    }
    $keyboard = function_exists('getMaxStartKeyboard') ? getMaxStartKeyboard() : null;
    $maxClient->sendMessage($chatId, $userMsg, $keyboard);
}

// 8. Уведомление администратора бота о поступлении оплаты
$adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
if (!empty($adminUserId) && $adminUserId !== '0') {
    $amountValue = $verified['amount']['value'] ?? (defined('AD_COMMERCIAL_PRICE') ? number_format(AD_COMMERCIAL_PRICE, 2, '.', '') : '50.00');

    if ($autoQueue) {
        $adminMsg = "💰 <b>Получена оплата за объявление #{$adId}!</b>\n\n"
                  . "• Сумма: {$amountValue} ₽ (СБП/ЮKassa)\n"
                  . "• ID платежа: <code>{$paymentId}</code>\n"
                  . "• Пользователь: /reply_{$chatId}\n"
                  . "• Статус: Добавлено в очередь публикации";
        $maxClient->sendMessage($adminUserId, $adminMsg);
    } else {
        // Режим Б: Ручная публикация админом
        // 1. Информационное сообщение администратору
        $adminMsg = "💰 <b>Получена оплата за коммерческое объявление #{$adId}!</b>\n\n"
                  . "• Сумма: {$amountValue} ₽ (СБП/ЮKassa)\n"
                  . "• ID платежа: <code>{$paymentId}</code>\n"
                  . "• Автор: /reply_{$chatId}\n"
                  . "• Статус: Готово к публикации";
        $maxClient->sendMessage($adminUserId, $adminMsg);

        // 2. Редактирование существующей карточки модерации администратора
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
        $adminKeyboard = getMaxAdminCardKeyboard($adId, $chatId, $hasAiError, 1);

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

// 9. Ответ серверу ЮKassa
http_response_code(200);
echo "OK";
