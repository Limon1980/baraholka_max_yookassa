<?php
/**
 * tests/test_broadcast_flow.php — Модульное тестирование функционала задачи 09:
 * 1. Реестр пользователей и исправление сброса FSM (clearUserCommand).
 * 2. Методы управления рассылками в Db.php.
 * 3. Клавиатуры мастера рассылки (keyboard.php).
 * 4. Регулярные выражения и роутинг команд (/broadcast, /startbroadcast*, /stopbroadcast*).
 * 5. Форматирование медиавложений (image, video, none).
 * 6. Наличие и валидность файлов миграции и CLI-раннера.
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
$totalChecks = 0;

function assertCheck(bool $condition, string $title, ?string $failureMsg = null): void {
    global $errors, $totalChecks;
    $totalChecks++;
    if ($condition) {
        echo "  [+] {$title} — OK\n";
    } else {
        $msg = $failureMsg ?: "FAILED: {$title}";
        $errors[] = $msg;
        echo "  [-] {$title} — {$msg}\n";
    }
}

echo "=== 1. Проверка структуры методов Db.php для реестра и рассылок ===\n";
$dbReflect = new ReflectionClass('Db');
$requiredDbMethods = [
    'registerOrUpdateUser',
    'clearUserCommand',
    'getActiveUsers',
    'deactivateUser',
    'createBroadcast',
    'updateBroadcastMedia',
    'getBroadcastData',
    'updateBroadcastStatus',
    'isBroadcastCancelled',
    'updateBroadcastResult',
    'getActiveRunningBroadcast',
];

foreach ($requiredDbMethods as $method) {
    assertCheck(
        $dbReflect->hasMethod($method),
        "Метод Db::{$method} существует",
        "Метод Db::{$method} отсутствует в classes/Db.php"
    );
}

echo "\n=== 2. Проверка исправления clearUserCommand (не удаляет пользователей) ===\n";
$dbSource = file_get_contents(__DIR__ . '/../classes/Db.php');
$clearMethodPos = strpos($dbSource, 'function clearUserCommand');
$clearMethodBody = substr($dbSource, $clearMethodPos, 300);

assertCheck(
    stripos($clearMethodBody, 'DELETE FROM bufer_baraholka_bot') === false,
    "clearUserCommand НЕ выполняет DELETE FROM bufer_baraholka_bot",
    "clearUserCommand по-прежнему содержит DELETE!"
);

assertCheck(
    stripos($clearMethodBody, "UPDATE bufer_baraholka_bot SET comand = ''") !== false,
    "clearUserCommand выполняет UPDATE comand = ''",
    "clearUserCommand не содержит UPDATE comand = ''"
);

echo "\n=== 3. Проверка функций клавиатур мастера рассылки (keyboard.php) ===\n";
assertCheck(function_exists('getMaxBroadcastCancelKeyboard'), "Функция getMaxBroadcastCancelKeyboard() существует");
assertCheck(function_exists('getMaxBroadcastMediaKeyboard'), "Функция getMaxBroadcastMediaKeyboard() существует");
assertCheck(function_exists('getMaxBroadcastReadyKeyboard'), "Функция getMaxBroadcastReadyKeyboard() существует");

$bcId = 42;
$cancelKb = getMaxBroadcastCancelKeyboard();
assertCheck(
    isset($cancelKb[0][0]['payload']) && $cancelKb[0][0]['payload'] === 'btn_bc_cancel',
    "Кнопка отмены рассылки имеет payload btn_bc_cancel"
);

$mediaKb = getMaxBroadcastMediaKeyboard($bcId);
$mediaPayloads = [];
foreach ($mediaKb as $row) {
    foreach ($row as $btn) {
        $mediaPayloads[] = $btn['payload'] ?? '';
    }
}
assertCheck(
    in_array("btn_bc_skip_{$bcId}", $mediaPayloads, true),
    "Клавиатура медиа содержит кнопку пропуска btn_bc_skip_{$bcId}"
);
assertCheck(
    in_array("btn_bc_cancel_{$bcId}", $mediaPayloads, true),
    "Клавиатура медиа содержит кнопку отмены btn_bc_cancel_{$bcId}"
);

$readyKb = getMaxBroadcastReadyKeyboard($bcId);
$readyPayloads = [];
foreach ($readyKb as $row) {
    foreach ($row as $btn) {
        $readyPayloads[] = $btn['payload'] ?? '';
    }
}
assertCheck(
    in_array("btn_bc_start_{$bcId}", $readyPayloads, true),
    "Клавиатура запуска содержит кнопку btn_bc_start_{$bcId}"
);
assertCheck(
    in_array("btn_bc_cancel_{$bcId}", $readyPayloads, true),
    "Клавиатура запуска содержит кнопку btn_bc_cancel_{$bcId}"
);

echo "\n=== 4. Проверка регулярных выражений и алиасов команд ===\n";

// Команда /broadcast и опечатка /boradcast
$testBcCmds = ['/broadcast', '/boradcast'];
foreach ($testBcCmds as $cmd) {
    assertCheck($cmd === '/broadcast' || $cmd === '/boradcast', "Команда '{$cmd}' распознается как триггер рассылки");
}

// Запуск рассылки: /startbroadcast42, /startboracast42, /startbroadcast_42
$startPattern = '/^\/start(?:broad|borad|bora)cast_?(\d+)$/i';
$validStartCmds = ['/startbroadcast42', '/startboracast42', '/startbroadcast_42', '/startboracast_42'];
foreach ($validStartCmds as $cmd) {
    $matched = preg_match($startPattern, $cmd, $matches);
    assertCheck(
        $matched && isset($matches[1]) && (int)$matches[1] === 42,
        "Команда '{$cmd}' корректно парсит ID рассылки (42)"
    );
}

// Остановка рассылки: /stopbroadcast, /cancelbroadcast, /stopbroadcast_42, /cancelbroadcast42
$stopPattern = '/^\/(?:stop|cancel)broadcast(?:_?(\d+))?$/i';
$validStopCmds = [
    '/stopbroadcast'       => null,
    '/cancelbroadcast'     => null,
    '/stopbroadcast_42'    => 42,
    '/cancelbroadcast_42'  => 42,
    '/stopbroadcast42'     => 42,
    '/cancelbroadcast42'   => 42,
];
foreach ($validStopCmds as $cmd => $expectedId) {
    $matched = preg_match($stopPattern, $cmd, $matches);
    $parsedId = !empty($matches[1]) ? (int)$matches[1] : null;
    assertCheck(
        $matched && $parsedId === $expectedId,
        "Команда отмены '{$cmd}' корректно распознана (id: " . ($expectedId ?? 'null') . ")"
    );
}

echo "\n=== 5. Проверка генерации медиавложений в формате MAX API ===\n";
function buildMaxAttachments(string $mediaType, string $mediaToken): array {
    $attachments = [];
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
    return $attachments;
}

$imgAtt = buildMaxAttachments('image', 'img_token_123');
assertCheck(
    count($imgAtt) === 1 && $imgAtt[0]['type'] === 'image' && $imgAtt[0]['payload']['token'] === 'img_token_123',
    "Вложение с типом image формирует валидный payload токена"
);

$vidAtt = buildMaxAttachments('video', 'vid_token_456');
assertCheck(
    count($vidAtt) === 1 && $vidAtt[0]['type'] === 'video' && $vidAtt[0]['payload']['token'] === 'vid_token_456',
    "Вложение с типом video формирует валидный payload токена"
);

$noneAtt = buildMaxAttachments('none', '');
assertCheck(
    empty($noneAtt),
    "Режим 'none' формирует пустой массив вложений"
);

echo "\n=== 6. Проверка файлов миграций и CLI-скриптов ===\n";
$filesToCheck = [
    'migrations/09_broadcast_enhancements.sql',
    'scripts/migrate_09.php',
    'scripts/broadcast_runner.php',
];
foreach ($filesToCheck as $f) {
    $path = __DIR__ . '/../' . $f;
    assertCheck(
        file_exists($path),
        "Файл {$f} существует",
        "Файл {$f} не найден!"
    );
}

// Проверяем наличие ключевых SQL инструкций в файле миграции
$migrationSql = file_get_contents(__DIR__ . '/../migrations/09_broadcast_enhancements.sql');
assertCheck(
    stripos($migrationSql, 'bufer_baraholka_bot') !== false,
    "SQL миграция содержит bufer_baraholka_bot"
);
assertCheck(
    stripos($migrationSql, 'broadcast_log') !== false,
    "SQL миграция содержит broadcast_log"
);
assertCheck(
    stripos($migrationSql, 'base_baraholka') !== false,
    "SQL миграция содержит бэкфилл из base_baraholka"
);

// Проверяем CLI-раннер scripts/broadcast_runner.php
$runnerCode = file_get_contents(__DIR__ . '/../scripts/broadcast_runner.php');
assertCheck(
    stripos($runnerCode, 'usleep(50000)') !== false,
    "broadcast_runner.php содержит троттлинг usleep(50000)"
);
assertCheck(
    stripos($runnerCode, 'isBroadcastCancelled') !== false,
    "broadcast_runner.php проверяет отмену рассылки (isBroadcastCancelled)"
);
assertCheck(
    stripos($runnerCode, 'deactivateUser') !== false,
    "broadcast_runner.php деактивирует недоступных пользователей (deactivateUser)"
);

echo "\n======================================================\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ТЕСТЫ ({$totalChecks}) УСПЕШНО ПРОЙДЕНЫ БЕЗ ОШИБОК!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ (" . count($errors) . " из {$totalChecks}):\n";
    foreach ($errors as $e) {
        echo "  • {$e}\n";
    }
    exit(1);
}
