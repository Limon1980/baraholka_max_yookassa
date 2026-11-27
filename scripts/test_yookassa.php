<?php
/**
 * scripts/test_yookassa.php — CLI-тестирование платежного модуля ЮKassa
 * 1. Проверка инициализации клиента YooKassaClient.
 * 2. Проверка генерации payload платежа (СБП, 54-ФЗ чек, metadata).
 * 3. При наличии настроек — тестовый сетевой запрос или инспекция параметров.
 *
 * Запуск: php scripts/test_yookassa.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/YooKassaClient.php';

echo "====================================================================\n";
echo "  ТЕСТИРОВАНИЕ КЛИЕНТА ПЛАТЕЖЕЙ ЮKASSA (v3)\n";
echo "====================================================================\n\n";

$client = new YooKassaClient();
$isTest = $client->isTestMode();
$activeShopId = $client->getShopId();

echo "1. Параметры конфигурации ЮKassa:\n";
echo "   - Режим магазина: " . ($isTest ? "🧪 ТЕСТОВЫЙ (YOOKASSA_TEST_MODE = true)" : "💼 БОЕВОЙ (YOOKASSA_TEST_MODE = false)") . "\n";
echo "   - Активный Shop ID: " . ($activeShopId ?: '(не задан)') . "\n";
echo "   - Боевой Shop ID: " . (defined('YOOKASSA_SHOP_ID') ? YOOKASSA_SHOP_ID : '-') . "\n";
echo "   - Тестовый Shop ID: " . (defined('YOOKASSA_TEST_SHOP_ID') ? YOOKASSA_TEST_SHOP_ID : '-') . "\n";
echo "   - Return URL: " . (defined('YOOKASSA_RETURN_URL') ? YOOKASSA_RETURN_URL : '-') . "\n";
echo "   - Чек Email: " . (defined('YOOKASSA_RECEIPT_EMAIL') ? YOOKASSA_RECEIPT_EMAIL : '-') . "\n\n";

echo "2. Проверка структуры полезной нагрузки платежа (Payload)...\n";
$testAdId = 999;
$testChatId = '123456789';
$testAmount = 100.00;
$testDesc = "Оплата коммерческой публикации #{$testAdId}";

$payload = $client->buildPaymentPayload($testAdId, $testChatId, $testAmount, $testDesc);

echo "   Сформированный JSON полезной нагрузки:\n";
echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";

// Проверки структуры
$checks = [
    'Сумма равна 100.00 RUB' => ($payload['amount']['value'] === '100.00' && $payload['amount']['currency'] === 'RUB'),
    'Тип подтверждения redirect' => (($payload['confirmation']['type'] ?? '') === 'redirect'),
    'Metadata содержит ad_id и chat_id' => ($payload['metadata']['ad_id'] === '999' && $payload['metadata']['chat_id'] === '123456789'),
    'Чек 54-ФЗ содержит позицию service с vat_code = 1' => (
        isset($payload['receipt']['items'][0]) &&
        $payload['receipt']['items'][0]['payment_subject'] === 'service' &&
        $payload['receipt']['items'][0]['vat_code'] === 1
    ),
    'Email плательщика заполнен' => !empty($payload['receipt']['customer']['email']),
];

$forceSbpFlag = !$isTest && defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true;
if ($forceSbpFlag) {
    $checks['Метод оплаты sbp (СБП) при YOOKASSA_FORCE_SBP = true'] = (($payload['payment_method_data']['type'] ?? '') === 'sbp');
} else {
    $checks['Способ оплаты не ограничен (доступны банковские карты, СБП и др.)'] = !isset($payload['payment_method_data']);
}

$allPassed = true;
foreach ($checks as $desc => $ok) {
    if ($ok) {
        echo "   [PASS] {$desc}\n";
    } else {
        echo "   [-] FAIL: {$desc}\n";
        $allPassed = false;
    }
}

echo "\n3. Проверка создания тестового платежа через API...\n";
$activeSecret = $isTest 
    ? (defined('YOOKASSA_TEST_SECRET_KEY') ? YOOKASSA_TEST_SECRET_KEY : '')
    : (defined('YOOKASSA_SECRET_KEY') ? YOOKASSA_SECRET_KEY : '');

if (!empty($activeShopId) && !empty($activeSecret) && !str_contains($activeSecret, 'YOUR_')) {
    echo "   Попытка отправки запроса создания платежа в ЮKassa (" . ($isTest ? "тестовый магазин" : "боевой магазин") . ")...\n";
    $result = $client->createPayment($testAdId, $testChatId, $testAmount, $testDesc);
    if ($result) {
        echo "   ✅ Платеж успешно создан в ЮKassa!\n";
        echo "   - Payment ID: {$result['payment_id']}\n";
        echo "   - Ссылка на оплату: {$result['confirmation_url']}\n";
    } else {
        $lastErr = $client->getLastError();
        echo "   ℹ Запрос к ЮKassa вернул ошибку: " . ($lastErr ?: 'неизвестная ошибка') . "\n";
        echo "   (Подробности записаны в logs/yookassa.log)\n";
    }
} else {
    echo "   ℹ Секретный ключ является заглушкой, сетевой запрос пропущен.\n";
}

echo "\n====================================================================\n";
if ($allPassed) {
    echo "🎉 ВСЕ ПРОВЕРКИ СТРУКТУРЫ КЛИЕНТА ЮKASSA УСПЕШНО ПРОЙДЕНЫ!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ В СТРУКТУРЕ ПЛАТЕЖА!\n";
    exit(1);
}
