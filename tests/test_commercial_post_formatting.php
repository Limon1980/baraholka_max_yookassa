<?php
/**
 * tests/test_commercial_post_formatting.php
 * Тест форматирования постов в канал и админских карточек для коммерческих объявлений
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../func.lib.php';

$errors = [];

// 1. Тест поста в канал с pay_status = 0 (бесплатное / не оплачено)
$adFree = [
    'id'        => 101,
    'chat_id'   => '123456',
    'username'  => 'ivan_test',
    'firstname' => 'Иван',
    'phone'     => '89991234567',
    'text'      => 'Продам диван б/у в хорошем состоянии.',
    'pay_status'=> 0,
    'pay_type'  => 'free',
];

$postFree = formatChannelPost($adFree);
if (str_contains($postFree, '✅ Оплачено')) {
    $errors[] = "FAIL: Пост с pay_status = 0 содержит '✅ Оплачено'. Текст поста:\n" . $postFree;
} else {
    echo "PASS: Пост с pay_status = 0 не содержит отметку '✅ Оплачено'\n";
}

// 2. Тест поста в канал с pay_status = 1 (оплаченное коммерческое)
$adPaid = [
    'id'        => 102,
    'chat_id'   => '123456',
    'username'  => 'ivan_test',
    'firstname' => 'Иван',
    'phone'     => '89991234567',
    'text'      => 'Сдам в аренду строительные леса, доставка по городу.',
    'pay_status'=> 1,
    'pay_type'  => 'commercial_paid',
];

$postPaid = formatChannelPost($adPaid);
if (str_contains($postPaid, '✅ Оплачено')) {
    $errors[] = "FAIL: Пост с pay_status = 1 содержит '✅ Оплачено'. В канале отметка оплаты не должна отображаться!";
} else {
    echo "PASS: Пост с pay_status = 1 не содержит отметку '✅ Оплачено' (канал чистый)\n";
}

// Проверка порядка: Автор -> 📢 @channel
$authorPos = strpos($postPaid, '👤 <a href="https://max.ru/ivan_test">Автор</a>');
$expectedChan = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';
$chanPos   = strpos($postPaid, "📢 <a href=\"https://max.ru/{$expectedChan}\">@{$expectedChan}</a>");
if ($authorPos !== false && $chanPos !== false && $authorPos < $chanPos) {
    echo "PASS: Порядок блоков корректен (Автор < Канал)\n";
} else {
    $errors[] = "FAIL: Нарушен порядок блоков в посте канала";
}

// 3. Тест карточки админа с pay_status = 1
$cardPaid = formatAdminCardPost($adPaid, 0, 'moderation');
if (str_contains($cardPaid, '💰 <b>Оплата:</b> ✅ Оплачено (50 ₽, СБП/ЮKassa)')) {
    echo "PASS: Карточка админа (pay_status=1) содержит корректную сумму 50 ₽ и отметку оплаты\n";
} else {
    $errors[] = "FAIL: Карточка админа (pay_status=1) не содержит ожидаемую строку оплаты. Получено:\n" . $cardPaid;
}

// 4. Тест карточки админа с pay_type = 'commercial_pending' и pay_status = 0
$adPending = [
    'id'        => 103,
    'chat_id'   => '123456',
    'username'  => 'ivan_test',
    'firstname' => 'Иван',
    'phone'     => '89991234567',
    'text'      => 'Услуги сантехника и электрика.',
    'pay_status'=> 0,
    'pay_type'  => 'commercial_pending',
];

$cardPending = formatAdminCardPost($adPending, 0, 'moderation');
if (str_contains($cardPending, '💰 <b>Оплата:</b> ⏳ Ожидается оплата (50 ₽, СБП отправлен автору)')) {
    echo "PASS: Карточка админа (pending) содержит статус ожидания оплаты 50 ₽\n";
} else {
    $errors[] = "FAIL: Карточка админа (pending) не содержит ожидаемую строку ожидания. Получено:\n" . $cardPending;
}

// 5. Тест карточки админа при отмене пользователем (pay_type = 'commercial_cancelled', status = 'cancelled')
$adCancelled = [
    'id'        => 104,
    'chat_id'   => '123456',
    'username'  => 'ivan_test',
    'firstname' => 'Иван',
    'phone'     => '89991234567',
    'text'      => 'Услуги сантехника и электрика.',
    'pay_status'=> 0,
    'pay_type'  => 'commercial_cancelled',
];

$cardCancelled = formatAdminCardPost($adCancelled, 0, 'cancelled');
if (str_contains($cardCancelled, '💰 <b>Оплата:</b> ❌ Пользователь отменил объявление')) {
    echo "PASS: Карточка админа содержит пометку '💰 Оплата: ❌ Пользователь отменил объявление'\n";
} else {
    $errors[] = "FAIL: Карточка админа не содержит ожидаемую строку отмены оплаты. Получено:\n" . $cardCancelled;
}

if (str_contains($cardCancelled, '🚫 <b>ОТМЕНЕНО АВТОРОМ (#104)</b>')) {
    echo "PASS: Карточка админа содержит заголовок отмены автором OK\n";
} else {
    $errors[] = "FAIL: Карточка админа не содержит заголовок 'ОТМЕНЕНО АВТОРОМ'. Получено:\n" . $cardCancelled;
}

// Итог
if (!empty($errors)) {
    echo "\nОШИБКИ (" . count($errors) . "):\n" . implode("\n", $errors) . "\n";
    exit(1);
}

echo "\nВсе тесты этапа 1 успешно пройдены!\n";
exit(0);
