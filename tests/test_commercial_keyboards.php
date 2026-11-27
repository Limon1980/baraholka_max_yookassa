<?php
/**
 * tests/test_commercial_keyboards.php
 * Тест генерации клавиатур модератора и оплаты для коммерческих объявлений
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../keyboard.php';

$errors = [];

// 1. Тест клавиатуры модератора при payStatus = 0 (кнопка cmd_pay_{adId} должна присутствовать)
$kbUnpaid = getMaxAdminCardKeyboard(555, '777888', false, 0);

$foundPayBtn = false;
$payBtnText = '';
$payBtnPayload = '';

foreach ($kbUnpaid as $row) {
    foreach ($row as $btn) {
        if (isset($btn['payload']) && $btn['payload'] === 'cmd_pay_555') {
            $foundPayBtn = true;
            $payBtnText = $btn['text'] ?? '';
            $payBtnPayload = $btn['payload'];
        }
    }
}

if (!$foundPayBtn) {
    $errors[] = "FAIL: В getMaxAdminCardKeyboard при payStatus = 0 не найдена кнопка cmd_pay_555";
} else {
    echo "PASS: Найдена кнопка cmd_pay_555 при payStatus = 0\n";
    if (str_contains($payBtnText, '50 ₽') && str_contains($payBtnText, 'СБП')) {
        echo "PASS: Текст кнопки оплаты корректен: '{$payBtnText}'\n";
    } else {
        $errors[] = "FAIL: Текст кнопки оплаты не содержит '50 ₽' или 'СБП': '{$payBtnText}'";
    }
}

// 2. Тест клавиатуры модератора при payStatus = 1 (кнопка cmd_pay_{adId} должна отсутствовать)
$kbPaid = getMaxAdminCardKeyboard(555, '777888', false, 1);
$foundPayBtnPaid = false;

foreach ($kbPaid as $row) {
    foreach ($row as $btn) {
        if (isset($btn['payload']) && str_starts_with($btn['payload'], 'cmd_pay_')) {
            $foundPayBtnPaid = true;
        }
    }
}

if ($foundPayBtnPaid) {
    $errors[] = "FAIL: В getMaxAdminCardKeyboard при payStatus = 1 НЕ должна отображаться кнопка cmd_pay_";
} else {
    echo "PASS: При payStatus = 1 кнопка cmd_pay_ отсутствует\n";
}

// 3. Проверка кнопок публикаций и действий при payStatus = 1
$foundPublish = false;
$foundQueue = false;
foreach ($kbPaid as $row) {
    foreach ($row as $btn) {
        if (isset($btn['payload']) && $btn['payload'] === 'cmd_post_555') {
            $foundPublish = true;
        }
        if (isset($btn['payload']) && $btn['payload'] === 'cmd_addlist_555') {
            $foundQueue = true;
        }
    }
}

if ($foundPublish && $foundQueue) {
    echo "PASS: Кнопки '🚀 Опубликовать' и '📥 В очередь' присутствуют при payStatus = 1\n";
} else {
    $errors[] = "FAIL: Кнопки публикации/очереди отсутствуют при payStatus = 1";
}

// 4. Тест клавиатуры оплаты для пользователя getMaxPaymentKeyboard
$testPayUrl = "https://yoomoney.ru/checkout/payments/v2/contract?orderId=2d6c1e5d";
$paymentKb = getMaxPaymentKeyboard($testPayUrl, 555);

if (count($paymentKb) !== 3) {
    $errors[] = "FAIL: getMaxPaymentKeyboard должен возвращать 3 строки кнопок";
}

$linkBtn = $paymentKb[0][0] ?? [];
$checkBtn = $paymentKb[1][0] ?? [];
$cancelBtn = $paymentKb[2][0] ?? [];

if (($linkBtn['type'] ?? '') === 'link' && ($linkBtn['url'] ?? '') === $testPayUrl) {
    echo "PASS: Кнопка-ссылка оплаты сформирована корректно\n";
    if (str_contains($linkBtn['text'] ?? '', '50 ₽') && str_contains($linkBtn['text'] ?? '', 'СБП')) {
        echo "PASS: Текст ссылки оплаты: '{$linkBtn['text']}'\n";
    } else {
        $errors[] = "FAIL: Текст ссылки оплаты не содержит '50 ₽' или 'СБП': " . ($linkBtn['text'] ?? '');
    }
} else {
    $errors[] = "FAIL: Ошибка в кнопке-ссылке оплаты: " . json_encode($linkBtn, JSON_UNESCAPED_UNICODE);
}

if (($checkBtn['payload'] ?? '') === 'check_pay_555') {
    echo "PASS: Кнопка проверки оплаты имеет payload 'check_pay_555'\n";
} else {
    $errors[] = "FAIL: Кнопка проверки оплаты неверная: " . json_encode($checkBtn, JSON_UNESCAPED_UNICODE);
}

if (($cancelBtn['payload'] ?? '') === 'cancel_ad_555') {
    echo "PASS: Кнопка отмены объявления имеет payload 'cancel_ad_555'\n";
} else {
    $errors[] = "FAIL: Кнопка отмены объявления неверная: " . json_encode($cancelBtn, JSON_UNESCAPED_UNICODE);
}

// Итог
if (!empty($errors)) {
    echo "\nОШИБКИ (" . count($errors) . "):\n" . implode("\n", $errors) . "\n";
    exit(1);
}

echo "\nВсе тесты этапа 2 успешно пройдены!\n";
exit(0);
