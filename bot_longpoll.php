<?php
/**
 * bot_longpoll.php — Скрипт Long Polling для локальной разработки и тестирования
 * 
 * Запуск: php bot_longpoll.php
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    die("Этот скрипт предназначен только для запуска из командной строки (CLI).\n");
}

ob_implicit_flush(true);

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

// Проверка наличия токена
if (empty(MAX_BOT_TOKEN) || MAX_BOT_TOKEN === 'YOUR_MAX_BOT_TOKEN_HERE') {
    echo "===============================================================\n";
    echo "❌ ОШИБКА: MAX_BOT_TOKEN не задан в config.php!\n";
    echo "===============================================================\n";
    echo "Пожалуйста, откройте файл config.php и вставьте токен вашего бота:\n";
    echo "  1. Перейдите в веб-интерфейс платформы MAX (или бота 'MAX для бизнеса')\n";
    echo "  2. Скопируйте токен бота (@your_bot_name)\n";
    echo "  3. Укажите его в config.php: define('MAX_BOT_TOKEN', 'ваш_токен');\n";
    echo "===============================================================\n";
    exit(1);
}

$client = new MaxApiClient();
$db = Db::getInstance();

echo "===============================================================\n";
echo "🤖 Запуск Long Polling для MAX Бота Барахолки\n";
echo "===============================================================\n";

// 1. Проверяем валидность токена через getMe
echo "📡 Проверка подключения к MAX API...\n";
$meResponse = $client->getMe();

if (!$meResponse['ok'] || empty($meResponse['data']['user_id'])) {
    echo "❌ Не удалось получить информацию о боте. Проверьте токен и доступ к сети.\n";
    if (!empty($meResponse['error'])) {
        echo "Ошибка: " . $meResponse['error'] . "\n";
    }
    exit(1);
}

$me = $meResponse['data'];
$botName = $me['name'] ?? 'Неизвестно';
$botId = $me['user_id'] ?? '—';
$botNick = $me['username'] ?? '';

echo "✅ Бот успешно авторизован!\n";
echo "   - Имя: {$botName}\n";
echo "   - ID:  {$botId}\n";
if ($botNick) {
    echo "   - Ник: @{$botNick}\n";
}
echo "---------------------------------------------------------------\n";
echo "ℹ️  Статус БД: " . ($db->isConnected() ? "✅ Подключено" : "⚠️ Нет связи (MySQL недоступен, работаем в автономном режиме)") . "\n";
echo "ℹ️  Канал в config.php: " . (!empty(MAX_CHANNEL_CHAT_ID) ? MAX_CHANNEL_CHAT_ID : "не задан (отправьте пост в канал для автоопределения)") . "\n";
echo "---------------------------------------------------------------\n";
echo "🚀 Ожидание событий (Long Polling активен). Для выхода нажмите Ctrl+C\n";
echo "===============================================================\n\n";

$marker = null;
$errorStreak = 0;

while (true) {
    try {
        $response = $client->getUpdates($marker, 50, 25);

        if (!$response['ok']) {
            $errorStreak++;
            if ($errorStreak >= 5) {
                echo "⚠️ Серия ошибок при получении updates: " . ($response['error'] ?? 'неизвестно') . ". Пауза 5 сек...\n";
                sleep(5);
            } else {
                sleep(1);
            }
            continue;
        }

        $errorStreak = 0;
        $data = $response['data'] ?? [];

        $updates = $data['updates'] ?? [];
        if (!empty($data['marker'])) {
            $marker = (int)$data['marker'];
        }

        if (empty($updates)) {
            continue;
        }

        foreach ($updates as $update) {
            $updateType = $update['update_type'] ?? 'unknown';
            $timeStr = date('H:i:s');
            
            echo "[{$timeStr}] Получено событие: {$updateType}\n";

            try {
                handleMaxUpdate($update, $client, $db);
            } catch (\Throwable $e) {
                echo "❌ Исключение при обработке события: " . $e->getMessage() . "\n";
                maxLog("Exception in handleMaxUpdate: " . $e->getMessage() . "\n" . $e->getTraceAsString(), 'errors.log');
            }
        }
    } catch (\Throwable $fatal) {
        echo "❌ Критическая ошибка цикла: " . $fatal->getMessage() . "\n";
        sleep(2);
    }
}
