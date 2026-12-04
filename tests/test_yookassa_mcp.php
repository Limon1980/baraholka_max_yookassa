<?php
/**
 * tests/test_yookassa_mcp.php
 * Автономный CLI-тест клиента ЮKassa MCP, кэширования схем, конвертации инструментов и tool calling
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/YooKassaMcpClient.php';
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../classes/AiModerator.php';

$errors = [];

echo "=== 1. Проверка конфигурации ЮKassa MCP и моделей ===\n";
if (!defined('YOOKASSA_MCP_URL') || empty(YOOKASSA_MCP_URL)) {
    $errors[] = "Константа YOOKASSA_MCP_URL не определена или пуста";
} else {
    echo "[+] YOOKASSA_MCP_URL = " . YOOKASSA_MCP_URL . " OK\n";
}

if (!defined('PIN_SLOT_ENABLED') || PIN_SLOT_ENABLED !== true) {
    $errors[] = "Константа PIN_SLOT_ENABLED должна быть true";
} else {
    echo "[+] PIN_SLOT_ENABLED = true OK\n";
}

if (!defined('PIN_PAYMENT_TRANSPORT') || PIN_PAYMENT_TRANSPORT !== 'mcp') {
    $errors[] = "PIN_PAYMENT_TRANSPORT должен быть 'mcp' по умолчанию";
} else {
    echo "[+] PIN_PAYMENT_TRANSPORT = mcp OK\n";
}

if (!defined('OPENROUTER_PIN_MODEL') || empty(OPENROUTER_PIN_MODEL)) {
    $errors[] = "Константа OPENROUTER_PIN_MODEL не определена";
} else {
    echo "[+] OPENROUTER_PIN_MODEL = " . OPENROUTER_PIN_MODEL . " OK\n";
}

if (!defined('PIN_TARIFF_6H_PRICE') || !defined('PIN_TARIFF_12H_PRICE') || !defined('PIN_TARIFF_24H_PRICE')) {
    $errors[] = "Тарифы закрепа не определены в конфигурации";
} else {
    echo "[+] Тарифы закрепов (6ч: " . PIN_TARIFF_6H_PRICE . " ₽, 12ч: " . PIN_TARIFF_12H_PRICE . " ₽, 24ч: " . PIN_TARIFF_24H_PRICE . " ₽) OK\n";
}

echo "\n=== 2. Проверка класса YooKassaMcpClient ===\n";
$ref = new ReflectionClass('YooKassaMcpClient');
$expectedMethods = [
    'sendJsonRpc',
    'getTools',
    'getOpenRouterTools',
    'callTool',
    'createPayment',
    'getPayment',
    'getDefaultToolsSchema',
    'getLastRequestStats',
    'getLastDiscoveryInfo',
];

foreach ($expectedMethods as $m) {
    if (!$ref->hasMethod($m)) {
        $errors[] = "Метод YooKassaMcpClient::{$m} отсутствует";
        echo "[-] YooKassaMcpClient::{$m} отсутствует\n";
    } else {
        echo "[+] YooKassaMcpClient::{$m} OK\n";
    }
}

echo "\n=== 3. Проверка кэширования и конвертации схемы инструментов MCP ===\n";
$client = new YooKassaMcpClient();

// Для автономности теста без сети задаем mock для tools/list (если кэш пуст)
$lastCreateArgs = null;
$client->setMockExecutor(function(string $method, array $params, int $id) use (&$lastCreateArgs) {
    if ($method === 'tools/list') {
        $tmpClient = new YooKassaMcpClient();
        return [
            'ok'     => true,
            'code'   => 200,
            'result' => ['tools' => $tmpClient->getDefaultToolsSchema()],
            'error'  => null,
        ];
    }
    if ($method === 'tools/call' && ($params['name'] ?? '') === 'create_payment') {
        $lastCreateArgs = $params['arguments'] ?? [];
        return [
            'ok'     => true,
            'code'   => 200,
            'result' => [
                'isError' => false,
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode([
                            'id'           => 'mock_pay_123456',
                            'status'       => 'pending',
                            'amount'       => ['value' => '100.00', 'currency' => 'RUB'],
                            'confirmation' => ['confirmation_url' => 'https://yookassa.ru/my/mock_pay_123456'],
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
            'error'  => null,
        ];
    }
    if ($method === 'tools/call' && ($params['name'] ?? '') === 'get_payment') {
        return [
            'ok'     => true,
            'code'   => 200,
            'result' => [
                'isError' => false,
                'content' => [
                    [
                        'type' => 'text',
                        'text' => json_encode([
                            'id'     => 'mock_pay_123456',
                            'status' => 'succeeded',
                        ]),
                    ],
                ],
            ],
            'error'  => null,
        ];
    }
    return ['ok' => false, 'code' => 400, 'result' => null, 'error' => 'Unknown mock method'];
});

// Проверка fallback схемы
$defaultTools = $client->getDefaultToolsSchema();
if (empty($defaultTools) || count($defaultTools) < 2) {
    $errors[] = "Резервная схема инструментов ЮKassa MCP некорректна";
} else {
    echo "[+] Резервная схема инструментов содержит " . count($defaultTools) . " инструмента OK\n";
}

// Проверка конвертации в OpenRouter
$openRouterTools = $client->getOpenRouterTools();
if (empty($openRouterTools) || !isset($openRouterTools[0]['function']['name'])) {
    $errors[] = "Конвертация схемы MCP в OpenRouter Tools завершилась с ошибкой";
} else {
    $names = array_column(array_column($openRouterTools, 'function'), 'name');
    if (!in_array('create_payment', $names, true) || !in_array('get_payment', $names, true)) {
        $errors[] = "Схема OpenRouter не содержит create_payment или get_payment";
    } else {
        echo "[+] Схема OpenRouter Tools корректно сформирована: " . implode(', ', $names) . " OK\n";
    }
}

echo "\n=== 4. Проверка вызова инструментов через mock ===\n";
$payment = $client->createPayment(100.00, 'Тестовый закреп #101 на 6 ч');
if (!$payment || $payment['payment_id'] !== 'mock_pay_123456' || empty($payment['confirmation_url'])) {
    $errors[] = "createPayment через Mock вернул некорректные данные: " . json_encode($payment);
    echo "[-] createPayment Mock FAILED\n";
} else {
    echo "[+] createPayment Mock: ID={$payment['payment_id']}, URL={$payment['confirmation_url']} OK\n";
}

if (defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === false && isset($lastCreateArgs['payment_method_data'])) {
    $errors[] = "При YOOKASSA_FORCE_SBP = false поле payment_method_data не должно ограничивать способ оплаты";
    echo "[-] payment_method_data не должен передаваться при YOOKASSA_FORCE_SBP=false FAILED\n";
} else {
    echo "[+] При YOOKASSA_FORCE_SBP=false способ оплаты не ограничен (совместимо с тестовым магазином ЮKassa) OK\n";
}

$stats = $client->getLastRequestStats();
if (empty($stats) || ($stats['http_code'] ?? 0) !== 200 || !isset($stats['duration_ms'])) {
    $errors[] = "getLastRequestStats не вернул корректную статистику запроса";
    echo "[-] getLastRequestStats FAILED\n";
} else {
    echo "[+] getLastRequestStats: code={$stats['http_code']}, duration_ms={$stats['duration_ms']} OK\n";
}

$getPay = $client->getPayment('mock_pay_123456');
if (!$getPay || ($getPay['status'] ?? '') !== 'succeeded') {
    $errors[] = "getPayment через Mock вернул статус != succeeded: " . json_encode($getPay);
    echo "[-] getPayment Mock FAILED\n";
} else {
    echo "[+] getPayment Mock: статус = succeeded OK\n";
}

echo "\n=== 5. Проверка поддержки tools и tool_calls в OpenRouterClient ===\n";
$orClient = new OpenRouterClient();
$orClient->setMockExecutor(function() {
    $mockResponse = [
        'id'      => 'gen-123',
        'choices' => [
            [
                'message' => [
                    'role'       => 'assistant',
                    'content'    => null,
                    'tool_calls' => [
                        [
                            'id'       => 'call_abc123',
                            'type'     => 'function',
                            'function' => [
                                'name'      => 'create_payment',
                                'arguments' => json_encode(['amount' => 100.00, 'description' => 'Закреп объявления #101 на 6 ч']),
                            ],
                        ],
                    ],
                ],
            ],
        ],
    ];
    return [json_encode($mockResponse), 0, '', 200];
});

$res = $orClient->chatCompletion(
    [['role' => 'user', 'content' => 'Закрепить объявление']],
    'Системный промпт',
    0.1,
    false,
    'google/gemini-2.5-flash',
    $openRouterTools
);

if (!$res['success'] || empty($res['tool_calls']) || $res['tool_calls'][0]['function']['name'] !== 'create_payment') {
    $errors[] = "OpenRouterClient не вернул корректный tool_calls: " . json_encode($res);
    echo "[-] OpenRouterClient tool_calls FAILED\n";
} else {
    echo "[+] OpenRouterClient tool_calls успешно распознан и распарсен OK\n";
}

echo "\n=== 6. Проверка сквозной логики AiModerator::moderateAndCreatePinnedPayment ===\n";
$aiModerator = new AiModerator($orClient);
$modResult = $aiModerator->moderateAndCreatePinnedPayment(
    'Продам холодильник б/у в отличном состоянии, доставка по городу',
    ['data:image/jpeg;base64,' . base64_encode('mock_image_bytes')],
    101,
    6,
    100.00,
    $client
);

if (!$modResult['approved'] || empty($modResult['payment_id']) || empty($modResult['confirmation_url'])) {
    $errors[] = "AiModerator::moderateAndCreatePinnedPayment завершился с ошибкой: " . json_encode($modResult);
    echo "[-] moderateAndCreatePinnedPayment (безопасный контент) FAILED\n";
} elseif (empty($modResult['trace_summary']) || ($modResult['trace_summary']['approved'] ?? false) !== true) {
    $errors[] = "AiModerator::moderateAndCreatePinnedPayment не вернул trace_summary при одобрении";
    echo "[-] trace_summary при одобрении FAILED\n";
} else {
    echo "[+] moderateAndCreatePinnedPayment одобрено через MCP: payment_id={$modResult['payment_id']}, url={$modResult['confirmation_url']} OK\n";
}

// Тест запрещенного контента
$orClient->setMockExecutor(function() {
    $mockResponse = [
        'id'      => 'gen-banned',
        'choices' => [
            [
                'message' => [
                    'role'       => 'assistant',
                    'content'    => 'Объявление отклонено: обнаружена реклама запрещенных курительных смесей и вейпов.',
                    'tool_calls' => null,
                ],
            ],
        ],
    ];
    return [json_encode($mockResponse), 0, '', 200];
});

$bannedResult = $aiModerator->moderateAndCreatePinnedPayment(
    'Продам вейп и жижи оптом',
    [],
    102,
    6,
    100.00,
    $client
);

if ($bannedResult['approved'] !== false || !str_contains($bannedResult['reason'], 'курительных')) {
    $errors[] = "AiModerator не отклонил запрещенное объявление: " . json_encode($bannedResult);
    echo "[-] moderateAndCreatePinnedPayment (запрещенный контент) FAILED\n";
} elseif (empty($bannedResult['trace_summary']) || ($bannedResult['trace_summary']['approved'] ?? true) !== false) {
    $errors[] = "AiModerator не вернул trace_summary с approved=false при отклонении";
    echo "[-] trace_summary при отклонении FAILED\n";
} else {
    echo "[+] moderateAndCreatePinnedPayment запрещенный контент отклонен без tool_call OK\n";
}

echo "\n============================================\n";
if (!empty($errors)) {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n" . implode("\n", $errors) . "\n";
    exit(1);
} else {
    echo "✅ ВСЕ ТЕСТЫ ЮKASSA MCP И VISION LLM УСПЕШНО ПРОЙДЕНЫ!\n";
    exit(0);
}
