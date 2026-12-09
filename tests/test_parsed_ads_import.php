<?php
/**
 * tests/test_parsed_ads_import.php
 * Автономный тест очистки текста, форматирования постов из парсера и методов Db (без БД и без config.php).
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../classes/Db.php';

$errors = [];

// 1. Проверка cleanParsedAdText() — удаление паттернов и нормализация пробелов
$rawText = "Продам велосипед   горный,  состояние отличное!\n\n\n\nЗвонить: +79991234567\nПодписывайтесь на @donor_channel и https://max.ru/donor_channel";
$cleaned = cleanParsedAdText($rawText, ['@donor_channel', 'https://max.ru/donor_channel']);

if (str_contains($cleaned, '@donor_channel') || str_contains($cleaned, 'https://max.ru/donor_channel')) {
    $errors[] = "FAIL: cleanParsedAdText не удалил паттерны донора. Получено:\n{$cleaned}";
} elseif (str_contains($cleaned, "\n\n\n")) {
    $errors[] = "FAIL: cleanParsedAdText не схлопнул лишние пустые строки. Получено:\n{$cleaned}";
} else {
    echo "PASS: cleanParsedAdText корректно удаляет ссылки на донора и нормализует переводы строк\n";
}

// 2. Проверка cleanParsedAdText() — аккуратная обрезка по границе слова до PARSER_MAX_TEXT_LEN
$longWord = str_repeat('велосипед ', 150); // ~1500 символов
$truncated = cleanParsedAdText($longWord);
$maxLen = defined('PARSER_MAX_TEXT_LEN') ? (int)PARSER_MAX_TEXT_LEN : 970;
if (mb_strlen($truncated, 'UTF-8') > $maxLen || !str_ends_with($truncated, '...')) {
    $errors[] = "FAIL: cleanParsedAdText некорректно обрезал длинный текст (len=" . mb_strlen($truncated, 'UTF-8') . ")";
} else {
    echo "PASS: cleanParsedAdText корректно обрезает текст до {$maxLen} символов\n";
}

// 3. Проверка formatChannelPost() при source_type = 'parser'
$adParser = [
    'id'          => 501,
    'chat_id'     => 'parser',
    'source_type' => 'parser',
    'username'    => '',
    'firstname'   => 'Канал-донор',
    'phone'       => '89991234567',
    'text'        => 'Продам детский самокат, почти новый.',
];
$postParser = formatChannelPost($adParser);
$expectedChan = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';

if (str_contains($postParser, '👤')) {
    $errors[] = "FAIL: formatChannelPost вывел строку автора '👤' для source_type='parser'. Получено:\n{$postParser}";
} elseif (!str_contains($postParser, '📞 Контакт:') || !str_contains($postParser, "@{$expectedChan}")) {
    $errors[] = "FAIL: formatChannelPost потерял телефон или ссылку на канал для парсера. Получено:\n{$postParser}";
} else {
    echo "PASS: formatChannelPost для source_type='parser' не выводит '👤 Автор', сохраняя контакт и канал\n";
}

// 4. Проверка formatChannelPost() при source_type = 'bot' (обратная совместимость)
$adBot = [
    'id'          => 502,
    'chat_id'     => '123456',
    'source_type' => 'bot',
    'username'    => 'ivan_test',
    'firstname'   => 'Иван',
    'phone'       => '89991234567',
    'text'        => 'Продам диван.',
];
$postBot = formatChannelPost($adBot);
if (!str_contains($postBot, '👤 <a href="https://max.ru/ivan_test">Автор</a>')) {
    $errors[] = "FAIL: formatChannelPost нарушил обратную совместимость для source_type='bot'. Получено:\n{$postBot}";
} else {
    echo "PASS: formatChannelPost для source_type='bot' сохраняет ссылку '👤 Автор'\n";
}

// 5. Проверка наличия новых методов в классе Db
if (!method_exists(Db::class, 'isParsedMessageExists') || !method_exists(Db::class, 'createParsedAd')) {
    $errors[] = "FAIL: В классе Db отсутствуют методы isParsedMessageExists или createParsedAd";
} else {
    echo "PASS: Методы Db::isParsedMessageExists и Db::createParsedAd определены\n";
}

// 6. Проверка hasExternalLinks()
if (!hasExternalLinks('Заходите на https://example.com') || !hasExternalLinks('Канал t.me/test_chan') || hasExternalLinks('Продам пальто, тел 89385151899')) {
    $errors[] = "FAIL: hasExternalLinks некорректно определяет ссылки";
} else {
    echo "PASS: hasExternalLinks корректно фильтрует посты со ссылками\n";
}

if (!empty($errors)) {
    echo "\nОШИБКИ (" . count($errors) . "):\n" . implode("\n", $errors) . "\n";
    exit(1);
}

echo "\nВсе тесты парсера донорских каналов успешно пройдены!\n";
exit(0);
