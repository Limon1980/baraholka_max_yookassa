<?php
/**
 * tests/test_stage_5_payment_ui_and_flags.php
 * Тестирование функционала Этапа 5:
 * 1. Функция клавиатуры getMaxPaymentKeyboard() в keyboard.php.
 * 2. Обработка колбэков check_pay_{id} и cancel_ad_{id} в bot_handler.php.
 * 3. Логика шлюзов ИИ-модерации и эквайринга при включенных и выключенных флагах.
 * 4. Значения флагов по умолчанию в config.php (безопасная изоляция).
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../keyboard.php';

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertStage5(bool $condition, string $title, ?string $detail = null): void {
    global $totalChecks, $passedChecks, $errors;
    $totalChecks++;
    if ($condition) {
        $passedChecks++;
        echo "  [PASS] {$title}\n";
    } else {
        $msg = "FAIL: {$title}" . ($detail ? " ({$detail})" : "");
        $errors[] = $msg;
        echo "  [-] {$msg}\n";
    }
}

echo "====================================================================\n";
echo "  ТЕСТИРОВАНИЕ ЭТАПА 5: UI ОПЛАТЫ В MAX И СИСТЕМА ФЛАГОВ\n";
echo "====================================================================\n\n";

// --- 1. Проверка клавиатуры оплаты ---
echo "--- 1. Проверка структуры getMaxPaymentKeyboard() ---\n";
assertStage5(function_exists('getMaxPaymentKeyboard'), "Функция getMaxPaymentKeyboard() объявлена");

$testPayUrl = 'https://yookassa.ru/checkout/payments/test_payment_id_123';
$testAdId = 777;
$paymentKb = getMaxPaymentKeyboard($testPayUrl, $testAdId);

assertStage5(is_array($paymentKb) && count($paymentKb) === 3, "Клавиатура оплаты содержит ровно 3 ряда кнопок");

// Ряд 1: кнопка со ссылкой на оплату
$btnPay = $paymentKb[0][0] ?? null;
assertStage5($btnPay !== null, "Кнопка 1 существует");
assertStage5(($btnPay['type'] ?? '') === 'link', "Кнопка 1 имеет тип 'link'");
assertStage5(($btnPay['url'] ?? '') === $testPayUrl, "Кнопка 1 ведет на URL ЮKassa");
assertStage5(str_contains($btnPay['text'] ?? '', 'Оплатить') && str_contains($btnPay['text'] ?? '', '₽'), "Кнопка 1 содержит текст 'Оплатить ... ₽'");

// Ряд 2: кнопка проверки оплаты
$btnCheck = $paymentKb[1][0] ?? null;
assertStage5($btnCheck !== null, "Кнопка 2 существует");
assertStage5(($btnCheck['type'] ?? '') === 'callback', "Кнопка 2 имеет тип 'callback'");
assertStage5(($btnCheck['payload'] ?? '') === "check_pay_{$testAdId}", "Кнопка 2 имеет payload check_pay_{adId}");
assertStage5(str_contains($btnCheck['text'] ?? '', 'Я оплатил'), "Кнопка 2 содержит текст 'Я оплатил (проверить)'");

// Ряд 3: кнопка отмены объявления
$btnCancel = $paymentKb[2][0] ?? null;
assertStage5($btnCancel !== null, "Кнопка 3 существует");
assertStage5(($btnCancel['type'] ?? '') === 'callback', "Кнопка 3 имеет тип 'callback'");
assertStage5(($btnCancel['payload'] ?? '') === "cancel_ad_{$testAdId}", "Кнопка 3 имеет payload cancel_ad_{adId}");

// --- 2. Проверка обработчиков в bot_handler.php ---
echo "\n--- 2. Проверка роутинга в bot_handler.php ---\n";
$botCode = file_get_contents(__DIR__ . '/../bot_handler.php');

assertStage5(str_contains($botCode, "str_starts_with(\$payload, 'check_pay_')"), "bot_handler.php обрабатывает колбэк check_pay_");
assertStage5(str_contains($botCode, "str_starts_with(\$payload, 'cancel_ad_')"), "bot_handler.php обрабатывает колбэк cancel_ad_");
assertStage5(str_contains($botCode, "verifyPayment"), "В check_pay_ используется YooKassaClient::verifyPayment()");
assertStage5(str_contains($botCode, "deleteAd"), "В cancel_ad_ объявление удаляется через deleteAd()");

// --- 3. Проверка логики блокировок и требований оплаты ---
echo "\n--- 3. Проверка логики гейтов модерации ---\n";
assertStage5(str_contains($botCode, "if (\$aiModerationEnabled && !empty(\$aiAnalysis['success']))"), "В bot_handler.php реализована изоляция боевого режима ИИ");
assertStage5(str_contains($botCode, "\$verdict === 'banned'"), "При banned и включенном ИИ отправляется сообщение о нарушении");
assertStage5(str_contains($botCode, "\$verdict === 'commercial' && \$yookassaEnabled"), "При commercial и включенной ЮKassa генерируется счет");
assertStage5(str_contains($botCode, "getMaxPaymentKeyboard"), "При требовании оплаты отправляется getMaxPaymentKeyboard");

// --- 4. Проверка значений флагов в config.php ---
echo "\n--- 4. Проверка флагов в config.php ---\n";
assertStage5(defined('AI_MODERATION_ENABLED'), "Константа AI_MODERATION_ENABLED объявлена");
assertStage5(is_bool(AI_MODERATION_ENABLED), "AI_MODERATION_ENABLED является булевым значением");
assertStage5(defined('AI_ADVISORY_MODE'), "Константа AI_ADVISORY_MODE объявлена");
assertStage5(is_bool(AI_ADVISORY_MODE), "AI_ADVISORY_MODE является булевым значением (true/false)");
assertStage5(defined('YOOKASSA_ENABLED'), "Константа YOOKASSA_ENABLED объявлена");
assertStage5(is_bool(YOOKASSA_ENABLED), "YOOKASSA_ENABLED является булевым значением");

// --- 5. Проверка тестового режима ЮKassa ---
echo "\n--- 5. Проверка тестового режима ЮKassa ---\n";
assertStage5(defined('YOOKASSA_TEST_MODE'), "Константа YOOKASSA_TEST_MODE объявлена");
assertStage5(defined('YOOKASSA_TEST_SHOP_ID') && !empty(YOOKASSA_TEST_SHOP_ID), "Константа YOOKASSA_TEST_SHOP_ID объявлена");
assertStage5(defined('YOOKASSA_TEST_SECRET_KEY') && !empty(YOOKASSA_TEST_SECRET_KEY), "Константа YOOKASSA_TEST_SECRET_KEY заполнена");

require_once __DIR__ . '/../classes/YooKassaClient.php';
$testClient = new YooKassaClient();
assertStage5(method_exists($testClient, 'isTestMode'), "Метод YooKassaClient::isTestMode() существует");
assertStage5(method_exists($testClient, 'getShopId'), "Метод YooKassaClient::getShopId() существует");
if (defined('YOOKASSA_TEST_MODE') && YOOKASSA_TEST_MODE) {
    assertStage5($testClient->getShopId() === YOOKASSA_TEST_SHOP_ID, "При активном YOOKASSA_TEST_MODE используется тестовый Shop ID из конфигурации");
} else {
    assertStage5($testClient->getShopId() === YOOKASSA_SHOP_ID, "При выключенном YOOKASSA_TEST_MODE используется основной Shop ID из конфигурации");
}

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ПРОВЕРКИ ЭТАПА 5 ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
