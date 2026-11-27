<?php
/**
 * tests/test_phone_formatting.php
 *
 * Исчерпывающий набор модульных тестов для проверки нормализации телефонов,
 * исключения коллизий с ценами/числами и неразрывного форматирования (Задачи 08 и 17).
 */

require_once __DIR__ . '/../func.lib.php';

$allPassed = true;
$testCount = 0;
$failCount = 0;

$nbsp = "\u{00A0}";
$p929 = "+7{$nbsp}929{$nbsp}429-09-38";

function assertEqual($name, $actual, $expected) {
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
echo " Запуск тестов нормализации телефонов (Задачи 08 и 17)\n";
echo "============================================================\n\n";

echo "--- 1. Коллизия «цена без р + телефон» (проблема из скриншота) ---\n";
$input1 = "Детский комбинезон. На холодную осень и теплую зиму. 800 89294290938";
assertEqual("get_phone: цена 800 + 11-значный номер", get_phone($input1), "+79294290938");
assertEqual("cat_phone: цена 800 + 11-значный номер", cat_phone($input1), "Детский комбинезон. На холодную осень и теплую зиму. 800 {$p929}");

echo "\n--- 2. Цена без р + 10-значный номер без префикса ---\n";
$input2 = "Детский комбинезон. На холодную осень и теплую зиму. 800 9294290938";
assertEqual("get_phone: цена 800 + 10-значный номер (9XX)", get_phone($input2), "+79294290938");
assertEqual("cat_phone: цена 800 + 10-значный номер (9XX)", cat_phone($input2), "Детский комбинезон. На холодную осень и теплую зиму. 800 {$p929}");

echo "\n--- 3. Цены 400, 450, 850, 900, 999 рядом с телефоном ---\n";
assertEqual("cat_phone: Платье 850", cat_phone("Платье 850 89294290938"), "Платье 850 {$p929}");
assertEqual("get_phone: Платье 850", get_phone("Платье 850 89294290938"), "+79294290938");

assertEqual("cat_phone: Кофта 450", cat_phone("Кофта 450 89294290938"), "Кофта 450 {$p929}");
assertEqual("get_phone: Кофта 450", get_phone("Кофта 450 89294290938"), "+79294290938");

assertEqual("cat_phone: Шапка 400", cat_phone("Шапка 400 89294290938"), "Шапка 400 {$p929}");
assertEqual("get_phone: Шапка 400", get_phone("Шапка 400 89294290938"), "+79294290938");

assertEqual("cat_phone: Куртка 900 (11-значный)", cat_phone("Куртка 900 89294290938"), "Куртка 900 {$p929}");
assertEqual("get_phone: Куртка 900 (11-значный)", get_phone("Куртка 900 89294290938"), "+79294290938");

assertEqual("cat_phone: Куртка 900 (10-значный)", cat_phone("Куртка 900 9294290938"), "Куртка 900 {$p929}");
assertEqual("get_phone: Куртка 900 (10-значный)", get_phone("Куртка 900 9294290938"), "+79294290938");

assertEqual("cat_phone: Пальто 999", cat_phone("Пальто 999 89294290938"), "Пальто 999 {$p929}");
assertEqual("get_phone: Пальто 999", get_phone("Пальто 999 89294290938"), "+79294290938");

echo "\n--- 4. Размеры и параметры ---\n";
assertEqual(
    "cat_phone: Размер 42-44, рост 140, цена 800 тел 89294290938",
    cat_phone("Размер 42-44, рост 140, цена 800 тел 89294290938"),
    "Размер 42-44, рост 140, цена 800 тел.{$nbsp}{$p929}"
);
assertEqual(
    "cat_phone: Колеса 185 65 15 тел 89294290938",
    cat_phone("Колеса 185 65 15 тел 89294290938"),
    "Колеса 185 65 15 тел.{$nbsp}{$p929}"
);
assertEqual(
    "cat_phone: с префиксом т. ",
    cat_phone("Диван 5000 т. 89294290938"),
    "Диван 5000 тел.{$nbsp}{$p929}"
);
assertEqual(
    "cat_phone: с префиксом т (без точки, скриншот 1)",
    cat_phone("Продам детский батут,есть запасные пружины. Цена 600р т +7 994 002-37-79"),
    "Продам детский батут,есть запасные пружины. Цена 600р тел.{$nbsp}+7{$nbsp}994{$nbsp}002-37-79"
);
assertEqual(
    "cat_phone: с префиксом контакт: ",
    cat_phone("Стол контакт: 89294290938"),
    "Стол тел.{$nbsp}{$p929}"
);

echo "\n--- 5. Текст без телефона с числами ---\n";
$input5 = "Размер 80-86, цена 800 руб";
assertEqual("get_phone: без телефона", get_phone($input5), null);
assertEqual("cat_phone: без телефона", cat_phone($input5), "Размер 80-86, цена 800 руб");

echo "\n--- 6. Сохранение переносов строк ---\n";
$input6 = "Комбинезон 800\n89294290938";
assertEqual("cat_phone: сохранение \\n", cat_phone($input6), "Комбинезон 800\n{$p929}");

echo "\n--- 7. Форматы телефонов ---\n";
assertEqual("cat_phone: 8 (929) 429-09-38", cat_phone("8 (929) 429-09-38"), $p929);
assertEqual("get_phone: 8 (929) 429-09-38", get_phone("8 (929) 429-09-38"), "+79294290938");

assertEqual("cat_phone: +79294290938", cat_phone("+79294290938"), $p929);
assertEqual("get_phone: +79294290938", get_phone("+79294290938"), "+79294290938");

assertEqual("cat_phone: 8-929-429-09-38", cat_phone("8-929-429-09-38"), $p929);
assertEqual("get_phone: 8-929-429-09-38", get_phone("8-929-429-09-38"), "+79294290938");

$p800 = "+7{$nbsp}800{$nbsp}555-35-35";
assertEqual("cat_phone: 88005553535", cat_phone("88005553535"), $p800);
assertEqual("get_phone: 88005553535", get_phone("88005553535"), "+78005553535");

$p423 = "+7{$nbsp}423{$nbsp}432-12-34";
assertEqual("cat_phone: 84234321234", cat_phone("84234321234"), $p423);
assertEqual("get_phone: 84234321234", get_phone("84234321234"), "+74234321234");

echo "\n--- 8. Технические ID и команды (не должны ломаться) ---\n";
$input8 = "ID автора: /reply_122404488";
assertEqual("get_phone: ID автора", get_phone($input8), null);
assertEqual("cat_phone: ID автора", cat_phone($input8), "ID автора: /reply_122404488");

echo "\n============================================================\n";
echo " Итог: Пройдено {$testCount} проверок, Ошибок: {$failCount}\n";
echo "============================================================\n";

if (!$allPassed) {
    exit(1);
}
echo "Все тесты успешно пройдены!\n";
