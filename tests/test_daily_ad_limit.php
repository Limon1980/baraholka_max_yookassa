<?php
/**
 * tests/test_daily_ad_limit.php
 *
 * Автономный тест для Задачи 26: Конфигурируемый суточный лимит объявлений (AD_DAILY_LIMIT)
 * Работает без реального config.php и без локальной БД.
 */

$errors = [];

function assertTrue(bool $condition, string $message, array &$errors): void {
    if ($condition) {
        echo "  PASS: {$message}\n";
    } else {
        echo "  FAIL: {$message}\n";
        $errors[] = $message;
    }
}

echo "====================================================\n";
echo " Тест Задачи 26: Конфигурируемый суточный лимит (AD_DAILY_LIMIT)\n";
echo "====================================================\n\n";

// -----------------------------------------------------------------------------
// 1. Проверка наличия AD_DAILY_LIMIT в config.sample.php
// -----------------------------------------------------------------------------
echo "[ТЕСТ 1] Проверка константы AD_DAILY_LIMIT в config.sample.php\n";
$configSamplePath = __DIR__ . '/../config.sample.php';
$configSampleContent = file_get_contents($configSamplePath);
assertTrue($configSampleContent !== false, 'config.sample.php успешно прочитан', $errors);
assertTrue(
    preg_match('/const\s+AD_DAILY_LIMIT\s*=\s*2\s*;/', (string)$configSampleContent) === 1,
    'В config.sample.php определена константа AD_DAILY_LIMIT = 2',
    $errors
);

// -----------------------------------------------------------------------------
// 2. Проверка getAdDailyLimit() и getRulesMessageText() в разных режимах
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 2] Проверка getAdDailyLimit() и getRulesMessageText()\n";
$funcLibPath = __DIR__ . '/../func.lib.php';

// 2a. Значение по умолчанию, если AD_DAILY_LIMIT не определена
$cmdDefault = 'php -r "require \'' . addslashes($funcLibPath) . '\'; echo json_encode([\'limit\' => getAdDailyLimit(), \'rules\' => getRulesMessageText()]);"';
$outDefault = json_decode((string)shell_exec($cmdDefault), true);
assertTrue(
    is_array($outDefault) && ($outDefault['limit'] ?? null) === 2,
    'Без константы AD_DAILY_LIMIT getAdDailyLimit() возвращает 2',
    $errors
);
assertTrue(
    is_array($outDefault) && str_contains((string)($outDefault['rules'] ?? ''), 'не более 2 объявлений в сутки'),
    'При лимите 2 правила содержат "не более 2 объявлений в сутки"',
    $errors
);

// 2b. Кастомный лимит AD_DAILY_LIMIT = 5
$cmdCustom = 'php -r "define(\'AD_DAILY_LIMIT\', 5); require \'' . addslashes($funcLibPath) . '\'; echo json_encode([\'limit\' => getAdDailyLimit(), \'rules\' => getRulesMessageText()]);"';
$outCustom = json_decode((string)shell_exec($cmdCustom), true);
assertTrue(
    is_array($outCustom) && ($outCustom['limit'] ?? null) === 5,
    'При AD_DAILY_LIMIT = 5 getAdDailyLimit() возвращает 5',
    $errors
);
assertTrue(
    is_array($outCustom) && str_contains((string)($outCustom['rules'] ?? ''), 'не более 5 объявлений в сутки'),
    'При AD_DAILY_LIMIT = 5 правила содержат "не более 5 объявлений в сутки"',
    $errors
);

// 2c. Отключённый лимит AD_DAILY_LIMIT = 0
$cmdZero = 'php -r "define(\'AD_DAILY_LIMIT\', 0); require \'' . addslashes($funcLibPath) . '\'; echo json_encode([\'limit\' => getAdDailyLimit(), \'rules\' => getRulesMessageText()]);"';
$outZero = json_decode((string)shell_exec($cmdZero), true);
assertTrue(
    is_array($outZero) && ($outZero['limit'] ?? null) === 0,
    'При AD_DAILY_LIMIT = 0 getAdDailyLimit() возвращает 0',
    $errors
);
assertTrue(
    is_array($outZero) && str_contains((string)($outZero['rules'] ?? ''), 'без ограничений по количеству объявлений в сутки'),
    'При AD_DAILY_LIMIT = 0 правила сообщают об отсутствии ограничений',
    $errors
);

// -----------------------------------------------------------------------------
// 3. Проверка отсутствия захардкоженного лимита в bot_handler.php
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 3] Проверка отсутствия жёстких проверок и текстов с цифрой 2 в bot_handler.php\n";
$botHandlerPath = __DIR__ . '/../bot_handler.php';
$botHandlerContent = (string)file_get_contents($botHandlerPath);

assertTrue(
    !str_contains($botHandlerContent, '$todayAds >= 2'),
    'В bot_handler.php отсутствует жёсткая проверка "$todayAds >= 2"',
    $errors
);
assertTrue(
    !str_contains($botHandlerContent, 'из 2'),
    'В bot_handler.php отсутствует жёсткий текст "из 2"',
    $errors
);
assertTrue(
    !str_contains($botHandlerContent, 'отправили 2 объявления'),
    'В bot_handler.php отсутствует жёсткий текст "отправили 2 объявления"',
    $errors
);
assertTrue(
    str_contains($botHandlerContent, 'getAdDailyLimit()'),
    'В bot_handler.php используется getAdDailyLimit()',
    $errors
);

echo "\n====================================================\n";
if (empty($errors)) {
    echo " ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО (100% PASS)\n";
    echo "====================================================\n";
    exit(0);
} else {
    echo " ОБНАРУЖЕНЫ ОШИБКИ (" . count($errors) . "):\n";
    foreach ($errors as $err) {
        echo "  - {$err}\n";
    }
    echo "====================================================\n";
    exit(1);
}
