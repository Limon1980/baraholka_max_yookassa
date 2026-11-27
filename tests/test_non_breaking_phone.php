<?php
/**
 * tests/test_non_breaking_phone.php
 *
 * Целевой автоматический модульный CLI-тест проверки неразрывного
 * форматирования телефонных номеров (NBSP / U+00A0) на мобильных экранах (Задача 17).
 */

require_once __DIR__ . '/../func.lib.php';

// Полифилл для сред без расширения mbstring (например базовый CLI на Windows)
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $string, ?string $encoding = 'UTF-8'): int {
        return iconv_strlen($string, $encoding ?? 'UTF-8');
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $string, int $start, ?int $length = null, ?string $encoding = 'UTF-8'): string {
        return iconv_substr($string, $start, $length ?? iconv_strlen($string, $encoding ?? 'UTF-8'), $encoding ?? 'UTF-8');
    }
}

$allPassed = true;
$testCount = 0;
$failCount = 0;

$nbsp = "\u{00A0}";

function assertTrue(string $name, bool $condition, string $details = ''): void {
    global $testCount, $failCount, $allPassed;
    $testCount++;
    if ($condition) {
        echo "  [PASS] {$name}\n";
    } else {
        $failCount++;
        $allPassed = false;
        echo "  [FAIL] {$name}\n";
        if (!empty($details)) {
            echo "         {$details}\n";
        }
    }
}

function assertEqual(string $name, mixed $actual, mixed $expected): void {
    global $testCount, $failCount, $allPassed;
    $testCount++;
    if ($actual === $expected) {
        echo "  [PASS] {$name}\n";
    } else {
        $failCount++;
        $allPassed = false;
        echo "  [FAIL] {$name}\n";
        echo "         Expected: " . var_export($expected, true) . "\n";
        echo "         Actual:   " . var_export($actual, true) . "\n";
    }
}

echo "============================================================\n";
echo " Тест неразрывного форматирования номеров NBSP (Задача 17)\n";
echo "============================================================\n\n";

// -------------------------------------------------------------
// 1. Проверка format_phone_pretty: длина, байты NBSP и отсутствие ASCII-пробелов
// -------------------------------------------------------------
echo "--- 1. Проверка структуры format_phone_pretty ---\n";
$phoneInput = '89940023779';
$pretty = format_phone_pretty($phoneInput);

assertTrue(
    "mb_strlen равен ровно 16 символам (+7 994 002-37-79)",
    mb_strlen($pretty, 'UTF-8') === 16,
    "Длина mb_strlen: " . mb_strlen($pretty, 'UTF-8')
);

assertTrue(
    "strlen равен 18 байтам (два 2-байтовых символа UTF-8 U+00A0)",
    strlen($pretty) === 18,
    "Длина strlen: " . strlen($pretty)
);

assertTrue(
    "Символ на индексе 2 (после +7) является NBSP U+00A0",
    mb_substr($pretty, 2, 1, 'UTF-8') === $nbsp
);

assertTrue(
    "Символ на индексе 6 (после кода DEF) является NBSP U+00A0",
    mb_substr($pretty, 6, 1, 'UTF-8') === $nbsp
);

assertTrue(
    "Внутри отформатированного номера отсутствуют стандартные ASCII-пробелы (0x20)",
    !str_contains($pretty, ' ')
);

assertEqual(
    "Байтовая структура отформатированного номера",
    bin2hex($pretty),
    bin2hex("+7\u{00A0}994\u{00A0}002-37-79")
);

// -------------------------------------------------------------
// 2. Проверка неразрывности префиксов (тел., т., т, контакт:) в cat_phone
// -------------------------------------------------------------
echo "\n--- 2. Неразрывность префиксов в cat_phone ---\n";
$expectedWithPrefix = 'тел.' . $nbsp . '+7' . $nbsp . '994' . $nbsp . '002-37-79';

$prefixes = [
    'тел. 89940023779'        => 'тел. 89940023779',
    'тел 89940023779'         => 'тел 89940023779',
    'телефон: 89940023779'    => 'телефон: 89940023779',
    'т. 89940023779'          => 'т. 89940023779',
    'т: 89940023779'          => 'т: 89940023779',
    'т 89940023779 (без точки)' => 'т 89940023779',
    'т +7 994 002-37-79'      => 'т +7 994 002-37-79',
    'контакт: 89940023779'    => 'контакт: 89940023779',
];

foreach ($prefixes as $label => $text) {
    assertEqual(
        "cat_phone префикс [{$label}]",
        cat_phone($text),
        $expectedWithPrefix
    );
}

// -------------------------------------------------------------
// 3. Проверка реальных кейсов из скриншотов пользователя
// -------------------------------------------------------------
echo "\n--- 3. Реальные кейсы из скриншотов дефекта ---\n";

// Скриншот 1: "Продам детский батут,есть запасные пружины. Цена 600р т +7 994 002-37-79"
$shot1 = "Продам детский батут,есть запасные пружины. Цена 600р т +7 994 002-37-79";
$res1 = cat_phone($shot1);
assertEqual(
    "Скриншот 1: батут с префиксом 'т +7'",
    $res1,
    "Продам детский батут,есть запасные пружины. Цена 600р {$expectedWithPrefix}"
);
assertTrue("Скриншот 1: нет обычного пробела внутри 'тел. +7'", !str_contains($res1, 'тел. +7'));
assertTrue("Скриншот 1: нет обычного пробела внутри '+7 994'", !str_contains($res1, '+7 994'));

// Скриншот 2: "Срочно требуется шиномонтажник, район сахпоселок. +7 994 099-97-61"
$shot2 = "Срочно требуется шиномонтажник, район сахпоселок. +7 994 099-97-61";
$res2 = cat_phone($shot2);
$expectedShot2Phone = "+7{$nbsp}994{$nbsp}099-97-61";
assertEqual(
    "Скриншот 2: шиномонтажник без префикса",
    $res2,
    "Срочно требуется шиномонтажник, район сахпоселок. {$expectedShot2Phone}"
);
assertTrue("Скриншот 2: номер неделим", !str_contains($res2, '+7 994'));

// Скриншот 3: "Сдам однокомнатную квартиру в центре на долгий срок +7 999 615-86-26"
$shot3 = "Сдам однокомнатную квартиру в центре на долгий срок +7 999 615-86-26";
$res3 = cat_phone($shot3);
$expectedShot3Phone = "+7{$nbsp}999{$nbsp}615-86-26";
assertEqual(
    "Скриншот 3: квартира без префикса",
    $res3,
    "Сдам однокомнатную квартиру в центре на долгий срок {$expectedShot3Phone}"
);

// -------------------------------------------------------------
// 4. Обратная совместимость с get_phone()
// -------------------------------------------------------------
echo "\n--- 4. Обратная совместимость с get_phone() ---\n";

assertEqual(
    "get_phone из строки с неразрывными пробелами NBSP",
    get_phone("+7{$nbsp}994{$nbsp}002-37-79"),
    "+79940023779"
);

assertEqual(
    "get_phone из полного блока 'тел.[NBSP]+7[NBSP]994[NBSP]002-37-79'",
    get_phone("тел.{$nbsp}+7{$nbsp}994{$nbsp}002-37-79"),
    "+79940023779"
);

// -------------------------------------------------------------
// 5. Поведение formatChannelPost() с неразрывными номерами
// -------------------------------------------------------------
echo "\n--- 5. Форматирование поста канала formatChannelPost() ---\n";

// Вариант А: телефон в тексте объявления
$adWithTextPhone = [
    'text' => "Продам велосипед т 89940023779",
    'phone' => '+79940023779',
    'username' => 'ivan_buyer',
    'user_id' => 12345
];
$postA = formatChannelPost($adWithTextPhone);
assertTrue(
    "formatChannelPost (телефон в тексте): содержит неразрывный блок",
    str_contains($postA, "тел.{$nbsp}+7{$nbsp}994{$nbsp}002-37-79")
);
assertTrue(
    "formatChannelPost (телефон в тексте): нет обычного пробела в номере",
    !str_contains($postA, '+7 994')
);

// Вариант Б: телефон только в отдельном поле $adInfo['phone']
$adWithFieldPhone = [
    'text' => "Продам отличный диван в хорошем состоянии",
    'phone' => '89940023779',
    'username' => 'ivan_buyer',
    'user_id' => 12345
];
$postB = formatChannelPost($adWithFieldPhone);
assertTrue(
    "formatChannelPost (телефон в поле): блок '📞 Контакт:' содержит NBSP",
    str_contains($postB, "📞 Контакт: +7{$nbsp}994{$nbsp}002-37-79")
);
assertTrue(
    "formatChannelPost (телефон в поле): нет обычного пробела в номере",
    !str_contains($postB, '📞 Контакт: +7 994')
);

echo "\n============================================================\n";
echo " Итог: Проверено {$testCount} утверждений, Ошибок: {$failCount}\n";
echo "============================================================\n";

if (!$allPassed) {
    exit(1);
}
echo "Все тесты неразрывного форматирования успешно пройдены!\n";
