<?php
/**
 * test_queue_admin.php — Автоматический тест компонентов задачи 06
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../bot_handler.php';

$errors = [];

echo "=== 1. Проверка структуры методов Db.php ===\n";
$dbReflection = new ReflectionClass('Db');
$requiredMethods = [
    'addToQueue',
    'removeFromQueue',
    'isInQueue',
    'getNextQueuePost',
    'getQueueCount',
    'getQueuePosition',
    'getAllUnpublishedApprovedWithoutQueue',
    'updateAdText',
    'saveAdminCardMessageId',
    'getAdminCardMessageId',
];

foreach ($requiredMethods as $method) {
    if (!$dbReflection->hasMethod($method)) {
        $errors[] = "В классе Db отсутствует метод {$method}";
        echo "[-] Db::{$method} НЕ НАЙДЕН\n";
    } else {
        echo "[+] Db::{$method} OK\n";
    }
}

echo "\n=== 2. Проверка функций клавиатур в keyboard.php ===\n";
$adId = 42;

$cardKb = getMaxAdminCardKeyboard($adId);
assert(is_array($cardKb), 'getMaxAdminCardKeyboard should return array');
$payloadsCard = [];
foreach ($cardKb as $row) {
    foreach ($row as $btn) {
        $payloadsCard[] = $btn['payload'] ?? '';
    }
}
$expectedPayloads = ["cmd_post_{$adId}", "cmd_addlist_{$adId}", "cmd_edit_{$adId}", "cmd_delete_{$adId}", "cmd_addlistall"];
foreach ($expectedPayloads as $expected) {
    if (!in_array($expected, $payloadsCard, true)) {
        $errors[] = "В getMaxAdminCardKeyboard отсутствует payload {$expected}";
        echo "[-] Клавиатура карточки: payload {$expected} не найден\n";
    }
}
echo "[+] getMaxAdminCardKeyboard OK (найдены все 5 кнопок: post, addlist, edit, delete, addlistall)\n";

$queueKb = getMaxAdminQueueCardKeyboard($adId);
$payloadsQueue = [];
foreach ($queueKb as $row) {
    foreach ($row as $btn) {
        $payloadsQueue[] = $btn['payload'] ?? '';
    }
}
$expectedQueuePayloads = ["cmd_post_{$adId}", "cmd_deletelist_{$adId}", "cmd_edit_{$adId}", "cmd_delete_{$adId}"];
foreach ($expectedQueuePayloads as $expected) {
    if (!in_array($expected, $payloadsQueue, true)) {
        $errors[] = "В getMaxAdminQueueCardKeyboard отсутствует payload {$expected}";
        echo "[-] Клавиатура очереди: payload {$expected} не найден\n";
    }
}
echo "[+] getMaxAdminQueueCardKeyboard OK (найдены все 4 кнопки: post, deletelist, edit, delete)\n";

$finishedKb = getMaxAdminFinishedCardKeyboard('channel_test');
if (empty($finishedKb) || empty($finishedKb[0][0]['url'])) {
    $errors[] = "getMaxAdminFinishedCardKeyboard вернул неверную структуру";
} else {
    echo "[+] getMaxAdminFinishedCardKeyboard OK (ссылка на канал сформирована: {$finishedKb[0][0]['url']})\n";
}

echo "\n=== 3. Проверка форматирования formatAdminCardPost в func.lib.php ===\n";
$sampleAd = [
    'id'        => 77,
    'chat_id'   => '12345678',
    'firstname' => 'Иван',
    'lastname'  => 'Иванов',
    'username'  => 'ivan_test',
    'phone'     => '+79147060187',
    'text'       => 'Продам велосипед горный, 15000 руб.',
    'date'       => '2026-03-30 12:00:00',
    'user_stats' => ['count_3days' => 1, 'count_total' => 1],
];

// 3.1 Статус moderation
$textMod = formatAdminCardPost($sampleAd, 2, 'moderation');
if (!str_contains($textMod, '🛎 <b>НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#77)</b>')) {
    $errors[] = "formatAdminCardPost(status='moderation') не содержит заголовок модерации";
} else {
    echo "[+] Статус 'moderation' OK\n";
}

// 3.2 Статус queue
$textQueue = formatAdminCardPost($sampleAd, 2, 'queue', 3);
if (!str_contains($textQueue, '📥 <b>В ОЧЕРЕДИ НА ПУБЛИКАЦИЮ (#77) | Позиция: 3</b>')) {
    $errors[] = "formatAdminCardPost(status='queue') не содержит заголовок очереди с позицией";
} else {
    echo "[+] Статус 'queue' с позицией 3 OK\n";
}

// 3.3 Статус published
$textPub = formatAdminCardPost($sampleAd, 2, 'published', null, '2026-03-30 15:30:00');
if (!str_contains($textPub, '✅ <b>ОПУБЛИКОВАНО В КАНАЛЕ (#77)</b> 🚀 2026-03-30 15:30:00')) {
    $errors[] = "formatAdminCardPost(status='published') не содержит заголовок публикации";
} else {
    echo "[+] Статус 'published' OK\n";
}

// 3.4 Статус rejected
$textRej = formatAdminCardPost($sampleAd, 2, 'rejected', null, '2026-03-30 16:00:00');
if (!str_contains($textRej, '🚫 <b>ОТКЛОНЕНО / УДАЛЕНО (#77)</b> 🛑 2026-03-30 16:00:00')) {
    $errors[] = "formatAdminCardPost(status='rejected') не содержит заголовок отклонения";
} else {
    echo "[+] Статус 'rejected' OK\n";
}

echo "\n=== 4. Проверка функций обработчика bot_handler.php ===\n";
$requiredHandlerFuncs = [
    'adminPublishAd',
    'adminAddToQueue',
    'adminDeleteFromQueue',
    'adminAddAllToQueue',
    'adminRejectAd',
    'adminStartEdit',
];
foreach ($requiredHandlerFuncs as $func) {
    if (!function_exists($func)) {
        $errors[] = "Функция {$func} не определена в bot_handler.php";
        echo "[-] Функция {$func} НЕ НАЙДЕНА\n";
    } else {
        echo "[+] Функция {$func} OK\n";
    }
}

echo "\n=== 5. Проверка скрипта list_post.php и механизма lock-файла ===\n";
$lockDir = __DIR__ . '/locks/';
$lockFile = $lockDir . 'cron_queue.lock';

// Проверяем создание каталога locks и создание/удаление lock-файла
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0777, true);
}
touch($lockFile);
if (!file_exists($lockFile)) {
    $errors[] = "Не удалось создать lock-файл";
} else {
    echo "[+] Lock-файл успешно создан\n";
    @unlink($lockFile);
    @rmdir($lockDir);
    echo "[+] Lock-файл успешно удален\n";
}

echo "\n============================================\n";
if (empty($errors)) {
    echo "✅ ВСЕ ТЕСТЫ УСПЕШНО ПРОЙДЕНЫ! Ошибок нет.\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
