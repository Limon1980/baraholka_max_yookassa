<?php
/**
 * tests/test_mcp_demo_tracer.php
 * Автономный CLI-тест подсистемы трассировки McpDemoTracer, маскирования секретов и карточек телеметрии
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/McpDemoTracer.php';

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertTracer(bool $condition, string $title, ?string $detail = null): void {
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
echo "  ТЕСТИРОВАНИЕ ПОДСИСТЕМЫ ТРАССИРОВКИ McpDemoTracer\n";
echo "====================================================================\n\n";

$tempLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp_demo_trace_test_' . uniqid() . '.jsonl';
if (file_exists($tempLog)) {
    @unlink($tempLog);
}

$tracer = new McpDemoTracer($tempLog);
$adId = 2841;
$traceId = 'mcp_2841_test0001';

// --- 1. Проверка маскирования секретов ---
echo "--- 1. Проверка maskSecret() ---\n";
$rawHeader = 'Authorization: Bearer secret_mcp_token_1234567890abcdef';
$maskedHeader = $tracer->maskSecret($rawHeader);
assertTracer(
    str_contains($maskedHeader, '***MASKED***') && !str_contains($maskedHeader, 'secret_mcp_token'),
    "Bearer-токен в строке маскируется"
);

$rawOrKey = 'Key sk-' . 'or-v1-abc1234567890xyz';
$maskedOrKey = $tracer->maskSecret($rawOrKey);
assertTracer(
    str_contains($maskedOrKey, '***MASKED***') && !str_contains($maskedOrKey, 'abc1234567890xyz'),
    "Ключ OpenRouter в строке маскируется"
);

$rawArr = [
    'authorization' => 'Bearer top_secret_xyz',
    'mcpToken'      => 'my_secret_mcp_token',
    'nested'        => ['apiKey' => 'sk-' . 'or-v1-secret999', 'safe' => 'hello'],
];
$maskedArr = $tracer->maskSecret($rawArr);
assertTracer(
    $maskedArr['authorization'] === 'Bearer ***MASKED***'
    && $maskedArr['mcpToken'] === '***MASKED***'
    && $maskedArr['nested']['apiKey'] === '***MASKED***'
    && $maskedArr['nested']['safe'] === 'hello',
    "Рекурсивное маскирование ключей в массивах работает корректно"
);

// --- 2. Запись всех 5 шагов трассировки ---
echo "\n--- 2. Запись 5 шагов трассировки в JSON Lines ---\n";
$tracer->logToolsDiscovery($adId, 'live_rpc', 7, ['create_payment'], 0, $traceId);
$tracer->logAgentDecision(
    $adId,
    'google/gemini-2.5-flash',
    2,
    ['url', 'base64'],
    850,
    true,
    'create_payment',
    [
        'amount'              => ['value' => '100.00', 'currency' => 'RUB'],
        'description'         => 'Закреп объявления #2841 на 6 ч',
        'payment_method_data' => ['type' => 'sbp'],
    ],
    null,
    [['function' => ['name' => 'create_payment']]],
    $traceId
);
$tracer->logRpcRequest(
    $adId,
    'create_payment',
    [
        'amount'              => ['value' => '100.00', 'currency' => 'RUB'],
        'description'         => 'Закреп объявления #2841 на 6 ч',
        'payment_method_data' => ['type' => 'sbp'],
        'token'               => 'should_be_masked_token',
    ],
    'https://mcp.yookassa.ru',
    $traceId
);
$tracer->logRpcResponse($adId, 200, 310, true, '2e123456-000f-5000-8000-1234567890ab', 'https://yookassa.ru/checkout/payments/mock', null, $traceId);
$tracer->logPaymentVerify($adId, '2e123456-000f-5000-8000-1234567890ab', 200, 195, 'succeeded', null, $traceId);

assertTracer(file_exists($tempLog), "Файл трассировки JSONL создан");

$lines = file($tempLog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
assertTracer(is_array($lines) && count($lines) === 5, "Записано ровно 5 строк JSONL");

$allValidJson = true;
$stepsFound = [];
foreach ($lines as $line) {
    $row = json_decode($line, true);
    if (!is_array($row) || empty($row['timestamp']) || empty($row['trace_id']) || !isset($row['ad_id'], $row['step'], $row['data'])) {
        $allValidJson = false;
    } else {
        $stepsFound[] = $row['step'];
    }
}
assertTracer($allValidJson, "Каждая строка является валидным JSON с обязательными полями");
assertTracer(
    $stepsFound === ['mcp_tools_discovery', 'llm_agent_decision', 'mcp_rpc_request', 'mcp_rpc_response', 'mcp_payment_verify'],
    "Последовательность 5 шагов трассировки соблюдена"
);

$rawLogContent = file_get_contents($tempLog);
assertTracer(
    !str_contains($rawLogContent, 'should_be_masked_token') && str_contains($rawLogContent, '***MASKED***'),
    "Секреты в файле JSONL надёжно замаскированы"
);

// --- 3. Чтение истории трейсов ---
echo "\n--- 3. Чтение истории getTracesByAd / getLastTraces / getLastAdId ---\n";
$tracer->logToolsDiscovery(9999, 'cache', 7, ['create_payment'], 120, 'mcp_9999_other');
assertTracer($tracer->getLastAdId() === 9999, "getLastAdId() возвращает последний ad_id (9999)");

$adTraces = $tracer->getTracesByAd($adId);
assertTracer(count($adTraces) === 5, "getTracesByAd(2841) возвращает ровно 5 записей");

$lastTraces = $tracer->getLastTraces(2);
assertTracer(count($lastTraces) === 2, "getLastTraces(2) возвращает последние 2 записи");

// --- 4. Форматирование HTML-карточек для MAX ---
echo "\n--- 4. Форматирование карточек телеметрии MAX ---\n";
$approvedCard = $tracer->formatTelemetryCard([
    'ad_id'          => 2841,
    'trace_id'       => $traceId,
    'source'         => 'live_rpc',
    'cache_age'      => 0,
    'total_tools'    => 7,
    'tools_passed'   => ['create_payment'],
    'model'          => 'google/gemini-2.5-flash',
    'text_len'       => 140,
    'photos_count'   => 2,
    'llm_duration'   => 850,
    'approved'       => true,
    'tool_call_name' => 'create_payment',
    'tool_call_args' => [
        'amount'              => ['value' => '100.00', 'currency' => 'RUB'],
        'description'         => 'Закреп объявления #2841 на 6 ч',
        'payment_method_data' => ['type' => 'sbp'],
    ],
    'mcp_http_code'  => 200,
    'mcp_duration'   => 310,
    'payment_id'     => '2e123456-000f-5000-8000-1234567890ab',
    'transport'      => 'mcp',
]);

assertTracer(
    str_contains($approvedCard, 'Трейс ИИ-агента и ЮKassa MCP (#2841)')
    && str_contains($approvedCard, 'ОДОБРЕНО')
    && str_contains($approvedCard, 'create_payment')
    && str_contains($approvedCard, '200 OK')
    && str_contains($approvedCard, '2e123456-000f-5000-8000-1234567890ab'),
    "Карточка при approved=true содержит все блоки телеметрии"
);

$rejectedCard = $tracer->formatTelemetryCard([
    'ad_id'          => 2842,
    'source'         => 'cache',
    'cache_age'      => 45,
    'total_tools'    => 7,
    'tools_passed'   => ['create_payment'],
    'model'          => 'google/gemini-2.5-flash',
    'text_len'       => 55,
    'photos_count'   => 1,
    'llm_duration'   => 620,
    'approved'       => false,
    'refusal_reason' => 'Обнаружена продажа запрещенных товаров',
]);

assertTracer(
    str_contains($rejectedCard, 'ОТКЛОНЕНО')
    && str_contains($rejectedCard, 'Обнаружена продажа запрещенных товаров')
    && str_contains($rejectedCard, 'Инструмент create_payment не вызывался (заблокировано политикой безопасности)'),
    "Карточка при approved=false содержит отказ и плашку блокировки create_payment"
);

$verifyCard = $tracer->formatVerifyCard(2841, '2e123456-000f-5000-8000-1234567890ab', 200, 195, 'succeeded');
assertTracer(
    str_contains($verifyCard, 'Трейс проверки оплаты ЮKassa MCP (#2841)')
    && str_contains($verifyCard, 'get_payment')
    && str_contains($verifyCard, 'succeeded')
    && str_contains($verifyCard, '✅'),
    "Карточка проверки оплаты formatVerifyCard() сформирована корректно"
);

@unlink($tempLog);

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ПРОВЕРКИ McpDemoTracer ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
