<?php
/**
 * set_webhook.php — CLI-утилита для управления Webhook и настройками бота MAX API
 * 
 * Примеры использования:
 *   php set_webhook.php me              — Проверить токен и профиль бота
 *   php set_webhook.php info            — Показать текущие подписки на вебхук
 *   php set_webhook.php set [url]       — Подписаться на вебхук (URL из конфига или аргумента)
 *   php set_webhook.php delete [url]    — Удалить вебхук
 *   php set_webhook.php commands        — Установить команды бота (/start, /help)
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    die("Этот скрипт запускается только из CLI.\n");
}

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/config.php')
        ? __DIR__ . '/config.php'
        : __DIR__ . '/config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/classes/MaxApiClient.php';

$client = new MaxApiClient();

$action = $argv[1] ?? 'help';
$paramUrl = $argv[2] ?? null;

echo "===============================================================\n";
echo "🛠  MAX Bot API Manager (Webhook & Bot Settings)\n";
echo "===============================================================\n\n";

switch ($action) {
    case 'me':
        echo "📡 Запрос информации о боте (GET /me)...\n";
        $me = $client->getMe();
        if ($me) {
            echo "✅ Успешно:\n";
            echo json_encode($me, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "❌ Ошибка получения данных бота. Проверьте MAX_BOT_TOKEN в config.php\n";
        }
        break;

    case 'info':
        echo "📡 Проверка текущих подписок (GET /subscriptions)...\n";
        $subs = $client->getSubscriptions();
        if ($subs !== null) {
            echo "✅ Текущие подписки:\n";
            echo json_encode($subs, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "❌ Ошибка при запросе подписок.\n";
        }
        break;

    case 'set':
        $url = $paramUrl ?: MAX_WEBHOOK_URL;
        if (empty($url) || str_contains($url, 'your-domain.example') || str_contains($url, 'example.com')) {
            echo "❌ Ошибка: укажите валидный URL вебхука в аргументе или в config.php (MAX_WEBHOOK_URL)\n";
            echo "Пример: php set_webhook.php set https://your-domain.ru/webhook.php\n";
            exit(1);
        }

        echo "📡 Регистрация Webhook на URL: {$url}...\n";
        $res = $client->subscribeWebhook($url);
        if ($res && empty($res['error'])) {
            echo "✅ Вебхук успешно установлен!\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "❌ Ошибка при установке вебхука:\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        }
        break;

    case 'delete':
        $url = $paramUrl ?: MAX_WEBHOOK_URL;
        if (empty($url) || str_contains($url, 'your-domain.example') || str_contains($url, 'example.com')) {
            $subs = $client->getSubscriptions();
            $url = $subs['data']['subscriptions'][0]['url'] ?? '';
        }
        if (empty($url)) {
            echo "❌ Ошибка: не найден URL активной подписки для удаления.\n";
            exit(1);
        }
        echo "📡 Удаление подписки Webhook: {$url}...\n";
        $res = $client->deleteSubscriptions($url);
        if (!empty($res['ok']) && !empty($res['data']['success'])) {
            echo "✅ Вебхук успешно удален!\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "❌ Ошибка при удалении вебхука:\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        }
        break;

    case 'commands':
        echo "📡 Установка команд бота (/start, /help)...\n";
        $commands = [
            [
                'name' => 'start',
                'description' => 'Главное меню барахолки'
            ],
            [
                'name' => 'help',
                'description' => 'Правила публикации объявлений'
            ]
        ];
        $res = $client->setMyCommands($commands);
        if ($res && empty($res['error'])) {
            echo "✅ Команды бота успешно обновлены в MAX API!\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            echo "❌ Ошибка при обновлении команд:\n";
            echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        }
        break;

    default:
        echo "Использование:\n";
        echo "  php set_webhook.php me              — Проверить токен и профиль бота\n";
        echo "  php set_webhook.php info            — Показать текущие вебхуки\n";
        echo "  php set_webhook.php set [url]       — Зарегистрировать вебхук\n";
        echo "  php set_webhook.php delete [url]    — Удалить вебхук\n";
        echo "  php set_webhook.php commands        — Установить команды меню (/start, /help)\n\n";
        break;
}
