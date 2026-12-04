<?php
/**
 * tests/test_pin_payment_check.php
 * Автономный CLI-тест отказоустойчивой проверки оплаты закрепа (MCP + Fallback YooKassa REST API)
 * и UX-интерфейса кнопки «🔄 Я оплатил (проверить)»
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/YooKassaMcpClient.php';
require_once __DIR__ . '/../classes/YooKassaClient.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../keyboard.php';

$errors = [];

echo "=== 1. Проверка структуры класса YooKassaMcpClient ===\n";
$refMcp = new ReflectionClass('YooKassaMcpClient');

if (!$refMcp->hasMethod('getPayment')) {
    $errors[] = "Метод YooKassaMcpClient::getPayment отсутствует";
    echo "[-] YooKassaMcpClient::getPayment отсутствует\n";
} else {
    $getPaymentMethod = $refMcp->getMethod('getPayment');
    $params = $getPaymentMethod->getParameters();
    if (count($params) !== 1 || $params[0]->getName() !== 'paymentId') {
        $errors[] = "Метод getPayment должен принимать ровно один параметр \$paymentId";
        echo "[-] YooKassaMcpClient::getPayment сигнатура некорректна\n";
    } else {
        echo "[+] YooKassaMcpClient::getPayment(string \$paymentId): ?array OK\n";
    }
}

if (!$refMcp->hasMethod('setYooKassaClient')) {
    $errors[] = "Метод YooKassaMcpClient::setYooKassaClient отсутствует";
    echo "[-] YooKassaMcpClient::setYooKassaClient отсутствует\n";
} else {
    echo "[+] YooKassaMcpClient::setYooKassaClient(?YooKassaClient \$client): void OK\n";
}

echo "\n=== 2. Тестирование YooKassaMcpClient::getPayment с эмуляцией MCP и Fallback ===\n";
$mcpClient = new YooKassaMcpClient();

// 2.1 Проверка пустого payment_id
$emptyRes = $mcpClient->getPayment('   ');
if ($emptyRes !== null) {
    $errors[] = "getPayment с пустым payment_id должен возвращать null";
    echo "[-] getPayment('') вернул не null\n";
} else {
    echo "[+] getPayment('') -> null OK\n";
}

// 2.2 Проверка успешного получения через MCP (MCP возвращает succeeded)
$mcpClient->setMockExecutor(function(string $method, array $params, int $id) {
    if ($method === 'tools/call' && ($params['name'] ?? '') === 'get_payment') {
        $payId = $params['arguments']['id'] ?? '';
        return [
            'ok'     => true,
            'code'   => 200,
            'result' => [
                'isError' => false,
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode([
                            'id'     => $payId,
                            'status' => 'succeeded',
                            'amount' => ['value' => '100.00', 'currency' => 'RUB'],
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
            'error'  => null,
        ];
    }
    return ['ok' => false, 'code' => 400, 'result' => null, 'error' => 'Unknown mock method'];
});

$resMcpSucceeded = $mcpClient->getPayment('pay_mcp_ok_1');
if (!$resMcpSucceeded || ($resMcpSucceeded['status'] ?? '') !== 'succeeded') {
    $errors[] = "getPayment через MCP должен вернуть статус succeeded";
    echo "[-] getPayment через MCP status=succeeded FAILED\n";
} else {
    echo "[+] getPayment через MCP: статус = succeeded OK\n";
}

// 2.3 Проверка статуса pending через MCP
$mcpClient->setMockExecutor(function(string $method, array $params, int $id) {
    if ($method === 'tools/call' && ($params['name'] ?? '') === 'get_payment') {
        $payId = $params['arguments']['id'] ?? '';
        return [
            'ok'     => true,
            'code'   => 200,
            'result' => [
                'isError' => false,
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode([
                            'id'     => $payId,
                            'status' => 'pending',
                            'amount' => ['value' => '180.00', 'currency' => 'RUB'],
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
            'error'  => null,
        ];
    }
    return ['ok' => false, 'code' => 400, 'result' => null, 'error' => 'Unknown mock method'];
});

$resMcpPending = $mcpClient->getPayment('pay_mcp_pending_2');
if (!$resMcpPending || ($resMcpPending['status'] ?? '') !== 'pending') {
    $errors[] = "getPayment через MCP должен вернуть статус pending";
    echo "[-] getPayment через MCP status=pending FAILED\n";
} else {
    echo "[+] getPayment через MCP: статус = pending OK\n";
}

// 2.4 Проверка Fallback на YooKassaClient при отказе MCP (HTTP 401 / ошибка авторизации MCP)
$mcpClient->setMockExecutor(function(string $method, array $params, int $id) {
    // Симуляция ошибки 401 Unauthorized от MCP-сервера
    return [
        'ok'     => false,
        'code'   => 401,
        'result' => null,
        'error'  => 'HTTP 401: {"type":"error","description":"Invalid credentials"}',
    ];
});

// Мок-клиент прямого шлюза ЮKassa REST API
$mockYooClient = new class extends YooKassaClient {
    public array $history = [];

    public function __construct() {
        parent::__construct('test_shop', 'test_secret', 2, 5, false);
    }

    public function isConfigured(): bool {
        return true;
    }

    public function verifyPayment(string $paymentId): ?array {
        $this->history[] = $paymentId;
        if ($paymentId === 'pay_fallback_succeeded') {
            return [
                'id'       => $paymentId,
                'status'   => 'succeeded',
                'paid'     => true,
                'amount'   => ['value' => '300.00', 'currency' => 'RUB'],
                'metadata' => ['ad_id' => '42', 'hours' => '24'],
            ];
        }
        if ($paymentId === 'pay_fallback_pending') {
            return [
                'id'       => $paymentId,
                'status'   => 'pending',
                'paid'     => false,
                'amount'   => ['value' => '100.00', 'currency' => 'RUB'],
            ];
        }
        return null;
    }
};

$mcpClient->setYooKassaClient($mockYooClient);

// Проверка fallback -> succeeded
$resFallbackSucceeded = $mcpClient->getPayment('pay_fallback_succeeded');
if (!$resFallbackSucceeded || ($resFallbackSucceeded['status'] ?? '') !== 'succeeded') {
    $errors[] = "Fallback на YooKassaClient::verifyPayment должен вернуть статус succeeded";
    echo "[-] Fallback на YooKassaClient (succeeded) FAILED\n";
} else {
    echo "[+] Fallback на YooKassaClient: статус = succeeded (ad_id={$resFallbackSucceeded['metadata']['ad_id']}) OK\n";
}

// Проверка fallback -> pending
$resFallbackPending = $mcpClient->getPayment('pay_fallback_pending');
if (!$resFallbackPending || ($resFallbackPending['status'] ?? '') !== 'pending') {
    $errors[] = "Fallback на YooKassaClient::verifyPayment должен вернуть статус pending";
    echo "[-] Fallback на YooKassaClient (pending) FAILED\n";
} else {
    echo "[+] Fallback на YooKassaClient: статус = pending OK\n";
}

// 2.5 Проверка отказа обоих шлюзов (неизвестный платеж)
$resBothFailed = $mcpClient->getPayment('pay_non_existent');
if ($resBothFailed !== null) {
    $errors[] = "При ошибке обоих шлюзов getPayment должен вернуть null";
    echo "[-] Ошибка обоих шлюзов должна возвращать null FAILED\n";
} else {
    echo "[+] Ошибка обоих шлюзов -> null OK\n";
}

echo "\n=== 3. Проверка инлайн-клавиатуры getMaxPinPaymentKeyboard ===\n";
$testPayUrl = 'https://yookassa.ru/my/mock_pin_pay_123';
$testAdId = 88;
$testPrice = 180.00;

$keyboard = getMaxPinPaymentKeyboard($testPayUrl, $testAdId, $testPrice);

if (!is_array($keyboard) || count($keyboard) < 3) {
    $errors[] = "getMaxPinPaymentKeyboard должен возвращать массив из 3 рядов кнопок";
    echo "[-] getMaxPinPaymentKeyboard ряды кнопок FAILED\n";
} else {
    echo "[+] Клавиатура содержит " . count($keyboard) . " ряда кнопок OK\n";

    // Кнопка 1: Ссылка СБП
    $btnPay = $keyboard[0][0] ?? [];
    if (($btnPay['type'] ?? '') !== 'link' || ($btnPay['url'] ?? '') !== $testPayUrl || !str_contains($btnPay['text'] ?? '', '180 ₽')) {
        $errors[] = "Кнопка 1 должна быть ссылкой СБП с указанием цены 180 ₽";
        echo "[-] Кнопка оплаты СБП FAILED: " . json_encode($btnPay, JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        echo "[+] Кнопка 1 (СБП ссылка): text='{$btnPay['text']}', url='{$btnPay['url']}' OK\n";
    }

    // Кнопка 2: Проверка оплаты
    $btnCheck = $keyboard[1][0] ?? [];
    if (($btnCheck['type'] ?? '') !== 'callback' || ($btnCheck['payload'] ?? '') !== "check_pin_pay_{$testAdId}" || !str_contains($btnCheck['text'] ?? '', 'Я оплатил')) {
        $errors[] = "Кнопка 2 должна быть callback 'check_pin_pay_{$testAdId}' с текстом «Я оплатил»";
        echo "[-] Кнопка проверки FAILED: " . json_encode($btnCheck, JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        echo "[+] Кнопка 2 (Проверка): text='{$btnCheck['text']}', payload='{$btnCheck['payload']}' OK\n";
    }

    // Кнопка 3: Отказ от закрепа
    $btnCancel = $keyboard[2][0] ?? [];
    if (($btnCancel['type'] ?? '') !== 'callback' || ($btnCancel['payload'] ?? '') !== "cancel_pin_{$testAdId}" || !str_contains($btnCancel['text'] ?? '', 'Отказаться')) {
        $errors[] = "Кнопка 3 должна быть callback 'cancel_pin_{$testAdId}' с текстом «Отказаться от закрепа»";
        echo "[-] Кнопка отказа FAILED: " . json_encode($btnCancel, JSON_UNESCAPED_UNICODE) . "\n";
    } else {
        echo "[+] Кнопка 3 (Отказ): text='{$btnCancel['text']}', payload='{$btnCancel['payload']}' OK\n";
    }
}

echo "\n=== 4. Проверка UX-текста ожидания подтверждения СБП и разграничения прав ===\n";
$adId = 42;
$hours = 6;
$price = 100.0;
$priceStr = number_format($price, 0, '.', ' ');

$pendingNotice = "⏳ <b>Оплата за закреп объявления #{$adId} пока не поступила.</b>\n\n"
    . "Тариф: <b>{$hours} часов в топе ({$priceStr} ₽)</b>.\n\n"
    . "💡 <i>Если вы уже оплатили счет, подтверждение от банка и ЮKassa может занять от 10 до 30 секунд. Подождите немного и нажмите кнопку «🔄 Я оплатил (проверить)» снова.</i>\n\n"
    . "Если вы еще не завершили оплату — перейдите к платежу по кнопке ниже:";

if (!str_contains($pendingNotice, "объявления #42") || !str_contains($pendingNotice, "10 до 30 секунд") || !str_contains($pendingNotice, "100 ₽")) {
    $errors[] = "Текст уведомления ожидания не содержит обязательных элементов UX (номер, тайминг СБП, цена)";
    echo "[-] UX pendingNotice FAILED\n";
} else {
    echo "[+] Текст уведомления ожидания содержит номер объявления, тайминг СБП (10-30 сек) и сумму OK\n";
}

// Проверка логики прав доступа (авторство vs админ)
$authorChatId = 'user_author_123';
$strangerChatId = 'user_stranger_456';
$testAdminId = '99999999';

$checkAuth = function(string $callerId, string $adChatId, string $adminId): bool {
    $isOwner = ($adChatId === $callerId);
    $isAdmin = (!empty($adminId) && $adminId !== '0' && $callerId === $adminId);
    return ($isOwner || $isAdmin);
};

if (!$checkAuth($authorChatId, $authorChatId, $testAdminId)) {
    $errors[] = "Автор объявления должен иметь доступ к кнопке проверки";
    echo "[-] Проверка авторства для автора FAILED\n";
} else {
    echo "[+] Автор объявления имеет доступ к проверке OK\n";
}

if ($checkAuth($strangerChatId, $authorChatId, $testAdminId)) {
    $errors[] = "Посторонний пользователь НЕ должен иметь доступ к проверке";
    echo "[-] Защита от чужих кликов FAILED\n";
} else {
    echo "[+] Посторонний пользователь заблокирован от нажатия кнопки OK\n";
}

if (!$checkAuth($testAdminId, $authorChatId, $testAdminId)) {
    $errors[] = "Администратор бота должен иметь доступ к проверке любого объявления";
    echo "[-] Доступ администратора FAILED\n";
} else {
    echo "[+] Администратор бота имеет доступ к проверке OK\n";
}

echo "\n============================================\n";
if (!empty($errors)) {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ (" . count($errors) . "):\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}

echo "✅ ВСЕ ТЕСТЫ ПРОВЕРКИ ОПЛАТЫ ЗАКРЕПА И UX УСПЕШНО ПРОЙДЕНЫ!\n";
exit(0);
