<?php
/**
 * webhook.php — Точка входа для приема входящих событий Webhook от MAX API
 * 
 * На продакшене веб-сервер (Nginx / Apache) направляет запросы от platform-api2.max.ru сюда.
 */

declare(strict_types=1);

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/config.php')
        ? __DIR__ . '/config.php'
        : __DIR__ . '/config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/classes/MaxApiClient.php';
require_once __DIR__ . '/classes/Db.php';
require_once __DIR__ . '/keyboard.php';
require_once __DIR__ . '/func.lib.php';
require_once __DIR__ . '/bot_handler.php';

// Устанавливаем HTTP-код 200 OK
http_response_code(200);
header('Content-Type: application/json; charset=utf-8');

// Читаем тело входящего запроса
$rawInput = file_get_contents('php://input');

if (empty($rawInput)) {
    echo json_encode(['status' => 'empty_input']);
    exit;
}

// Логируем сырой запрос для аудита
maxLog("[WEBHOOK_RAW] " . $rawInput, 'webhook.log');

$data = json_decode($rawInput, true);

if (!is_array($data) || empty($data['update_type'])) {
    echo json_encode(['status' => 'invalid_json_or_update']);
    exit;
}

// Завершаем HTTP-соединение с сервером MAX до выполнения тяжелой логики (если доступен FastCGI)
if (function_exists('fastcgi_finish_request')) {
    echo json_encode(['status' => 'ok']);
    fastcgi_finish_request();
}

try {
    $client = new MaxApiClient();
    $db = Db::getInstance();

    handleMaxUpdate($data, $client, $db);
} catch (\Throwable $e) {
    maxLog("Webhook handler error: " . $e->getMessage() . "\n" . $e->getTraceAsString(), 'errors.log');
}

if (!function_exists('fastcgi_finish_request')) {
    echo json_encode(['status' => 'ok']);
}
