<?php
/**
 * tests/test_mcp_demo_polish.php
 * Автономный CLI-тест для задачи 24:
 * - Идемпотентность фоновой автопроверки MCP-оплат (checkAndProcessPayment)
 * - Сброс слота закрепа /unpin (resetPinSlot / resetAllActiveAndPendingPins)
 * - Парсинг и форматирование событий mcp_demo_trace.jsonl в scripts/watch_mcp.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/YooKassaMcpClient.php';
require_once __DIR__ . '/../classes/McpDemoTracer.php';
require_once __DIR__ . '/../classes/PinnedPostService.php';
require_once __DIR__ . '/../scripts/cron_check_mcp_payments.php';
require_once __DIR__ . '/../scripts/watch_mcp.php';

$errors = [];

// --- Вспомогательные моки без реальной БД и сети ---

class MockPolishDb extends Db {
    public array $ads = [];
    public array $executedSql = [];
    public int $setPinPaidCalls = 0;
    public int $setAdModerationCalls = 0;

    public function __construct() {
        // Не вызываем parent::__construct(), чтобы не подключаться к MySQL
    }

    public function isConnected(): bool {
        return true;
    }

    public function query(string $sql, array $params = []): array {
        if (str_contains($sql, "pin_status IN ('active', 'paid', 'pending_payment')")) {
            $res = [];
            foreach ($this->ads as $ad) {
                if (in_array($ad['pin_status'] ?? '', ['active', 'paid', 'pending_payment'], true)) {
                    $res[] = $ad;
                }
            }
            return $res;
        }
        return [];
    }

    public function execute(string $sql, array $params = []): bool {
        $this->executedSql[] = $sql;
        if (str_contains($sql, "SET pin_status = 'expired'")) {
            foreach ($this->ads as &$ad) {
                if (in_array($ad['pin_status'] ?? '', ['active', 'paid'], true)) {
                    $ad['pin_status'] = 'expired';
                }
            }
            return true;
        }
        if (str_contains($sql, "SET pin_status = 'cancelled'")) {
            foreach ($this->ads as &$ad) {
                if (($ad['pin_status'] ?? '') === 'pending_payment') {
                    $ad['pin_status'] = 'cancelled';
                    $ad['pay_type'] = 'free';
                }
            }
            return true;
        }
        return true;
    }

    public function getAdInfo(int $id): ?array {
        return $this->ads[$id] ?? null;
    }

    public function getPendingMcpPinAds(int $limit = 10): array {
        $res = [];
        foreach ($this->ads as $ad) {
            if (($ad['pin_status'] ?? '') === 'pending_payment' && !empty($ad['mcp_payment_id'])) {
                $res[] = $ad;
            }
        }
        return array_slice($res, 0, $limit);
    }

    public function setPinPaid(int $adId): bool {
        $this->setPinPaidCalls++;
        if (isset($this->ads[$adId])) {
            $this->ads[$adId]['pin_status'] = 'paid';
            $this->ads[$adId]['pay_status'] = 1;
            $this->ads[$adId]['pay_type'] = 'pin_paid';
        }
        return true;
    }

    public function setAdModeration(int $id, int $moder, int $post = 0, ?string $publishedAt = null): bool {
        $this->setAdModerationCalls++;
        if (isset($this->ads[$id])) {
            $this->ads[$id]['moder'] = $moder;
            $this->ads[$id]['post'] = $post;
        }
        return true;
    }

    public function getAdPhotos(int $ad_id): array {
        return [];
    }

    public function getAdminCardMessageId(int $postId): ?string {
        return null;
    }

    public function saveAdminCardMessageId(int $postId, string $messageId): bool {
        return true;
    }
}

class MockPolishMaxClient extends MaxApiClient {
    public array $sentMessages = [];
    public array $editedMessages = [];
    public array $unpinCalls = [];
    public bool $throwOnUnpin = false;

    public function __construct() {
        parent::__construct('mock_token', 'https://example.invalid');
    }

    public function sendMessage(
        string|int $targetId,
        string $text,
        array $buttons = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true,
        bool $isChat = false
    ): array {
        $this->sentMessages[] = [
            'target_id' => (string)$targetId,
            'text'      => $text,
            'buttons'   => $buttons,
        ];
        return [
            'success' => true,
            'data'    => ['message' => ['body' => ['mid' => 'mid_mock_' . count($this->sentMessages)]]],
        ];
    }

    public function editMessage(
        string $messageId,
        string $text,
        array $buttons = [],
        array $attachments = [],
        string $format = 'html'
    ): array {
        $this->editedMessages[] = ['mid' => $messageId, 'text' => $text];
        return ['success' => true];
    }

    public function unpinMessage(string|int $chatId): array {
        $this->unpinCalls[] = (string)$chatId;
        if ($this->throwOnUnpin) {
            throw new \RuntimeException('Already unpinned mock error');
        }
        return ['success' => true];
    }
}

echo "=== 1. Проверка сигнатур методов Db и PinnedPostService ===\n";
$dbRef = new ReflectionClass('Db');
foreach (['getPendingMcpPinAds', 'resetAllActiveAndPendingPins'] as $method) {
    if (!$dbRef->hasMethod($method)) {
        $errors[] = "Метод Db::{$method} отсутствует";
        echo "[-] Db::{$method} отсутствует\n";
    } else {
        echo "[+] Db::{$method} OK\n";
    }
}

$pinRef = new ReflectionClass('PinnedPostService');
foreach (['checkAndProcessPayment', 'resetPinSlot'] as $method) {
    if (!$pinRef->hasMethod($method)) {
        $errors[] = "Метод PinnedPostService::{$method} отсутствует";
        echo "[-] PinnedPostService::{$method} отсутствует\n";
    } else {
        echo "[+] PinnedPostService::{$method} OK\n";
    }
}

echo "\n=== 2. Тест идемпотентности checkAndProcessPayment и автопроверки ===\n";
$tempTraceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp_polish_trace_' . uniqid('', true) . '.jsonl';
$tracer = new McpDemoTracer($tempTraceFile);
$mockDb = new MockPolishDb();
$mockDb->ads[501] = [
    'id'                 => 501,
    'chat_id'            => 'user_501',
    'text'               => 'Ремонт техники. +7 900 000-00-00',
    'pin_status'         => 'pending_payment',
    'pin_duration_hours' => 6,
    'pin_price'          => 100.00,
    'mcp_payment_id'     => 'pay_mcp_501',
    'moder'              => 0,
    'post'               => 0,
];

$mockMax = new MockPolishMaxClient();
$mcpClient = new YooKassaMcpClient();
$mcpStatusToReturn = 'pending';
$mcpClient->setMockExecutor(function(string $method, array $params, int $id) use (&$mcpStatusToReturn) {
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
                            'id'     => $params['arguments']['id'] ?? '',
                            'status' => $mcpStatusToReturn,
                        ], JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
            'error'  => null,
        ];
    }
    return ['ok' => false, 'code' => 400, 'result' => null, 'error' => 'Unknown mock method'];
});

$pinService = new PinnedPostService();

// 2.1 Статус pending -> оплата не подтверждена, статус в БД остаётся pending_payment
$passPending = runMcpPaymentsCheckPass($mockDb, $pinService, $mockMax, $mcpClient, $tracer, true);
if ($passPending['checked'] !== 1 || $passPending['paid'] !== 0 || $passPending['pending'] !== 1) {
    $errors[] = "Ожидался результат checked=1, paid=0, pending=1 при статусе pending";
    echo "[-] runMcpPaymentsCheckPass(pending) FAILED\n";
} else {
    echo "[+] runMcpPaymentsCheckPass(pending) OK\n";
}

// 2.2 Статус succeeded -> переводится в paid, отправляется уведомление пользователю
$mcpStatusToReturn = 'succeeded';
$passPaid = runMcpPaymentsCheckPass($mockDb, $pinService, $mockMax, $mcpClient, $tracer, true);
if ($passPaid['checked'] !== 1 || $passPaid['paid'] !== 1 || ($mockDb->ads[501]['pin_status'] ?? '') !== 'paid') {
    $errors[] = "Ожидался перевод в paid и paid=1 при статусе succeeded";
    echo "[-] runMcpPaymentsCheckPass(succeeded) FAILED\n";
} else {
    echo "[+] runMcpPaymentsCheckPass(succeeded) -> pin_status=paid OK\n";
}

$messagesCountAfterFirstPaid = count($mockMax->sentMessages);
$setPinPaidCallsAfterFirst = $mockDb->setPinPaidCalls;
if ($messagesCountAfterFirstPaid < 1) {
    $errors[] = "После подтверждения оплаты должно быть отправлено уведомление пользователю";
    echo "[-] Уведомление пользователю не отправлено\n";
} else {
    echo "[+] Уведомление пользователю отправлено ({$messagesCountAfterFirstPaid} сообщ.) OK\n";
}

// 2.3 Повторный вызов checkAndProcessPayment при уже paid -> не должен слать дубль!
$secondCall = $pinService->checkAndProcessPayment(501, 'user_501', $mockDb, $mockMax, $mcpClient, $tracer);
if (empty($secondCall['already_processed']) || empty($secondCall['paid'])) {
    $errors[] = "Повторный вызов checkAndProcessPayment должен вернуть already_processed=true";
    echo "[-] Идемпотентность checkAndProcessPayment (paid) FAILED\n";
} elseif (count($mockMax->sentMessages) !== $messagesCountAfterFirstPaid || $mockDb->setPinPaidCalls !== $setPinPaidCallsAfterFirst) {
    $errors[] = "Повторный вызов checkAndProcessPayment отправил дубль сообщения или повторно вызвал setPinPaid";
    echo "[-] Защита от дубля при повторном вызове FAILED\n";
} else {
    echo "[+] Идемпотентность checkAndProcessPayment (без дублей при paid) OK\n";
}

// 2.4 Повторный вызов при уже active -> тоже без дублей
$mockDb->ads[501]['pin_status'] = 'active';
$thirdCall = $pinService->checkAndProcessPayment(501, 'user_501', $mockDb, $mockMax, $mcpClient, $tracer);
if (empty($thirdCall['already_processed']) || count($mockMax->sentMessages) !== $messagesCountAfterFirstPaid) {
    $errors[] = "Вызов checkAndProcessPayment при статусе active должен вернуть already_processed=true без отправки сообщений";
    echo "[-] Идемпотентность checkAndProcessPayment (active) FAILED\n";
} else {
    echo "[+] Идемпотентность checkAndProcessPayment (active) OK\n";
}

echo "\n=== 3. Тест сброса слота /unpin (resetAllActiveAndPendingPins и resetPinSlot) ===\n";
$mockDb->ads = [
    601 => ['id' => 601, 'pin_status' => 'active', 'pinned_message_id' => 'mid_active_601'],
    602 => ['id' => 602, 'pin_status' => 'pending_payment', 'pinned_message_id' => ''],
    603 => ['id' => 603, 'pin_status' => 'paid', 'pinned_message_id' => ''],
];
$mockMax->unpinCalls = [];
$resetStats = $pinService->resetPinSlot($mockMax, $mockDb);

if (($resetStats['reset_count'] ?? 0) !== 3 ||
    ($resetStats['expired_count'] ?? 0) !== 2 ||
    ($resetStats['cancelled_count'] ?? 0) !== 1 ||
    ($mockDb->ads[601]['pin_status'] ?? '') !== 'expired' ||
    ($mockDb->ads[602]['pin_status'] ?? '') !== 'cancelled' ||
    ($mockDb->ads[603]['pin_status'] ?? '') !== 'expired'
) {
    $errors[] = "Некорректные статусы или счетчики после resetPinSlot";
    echo "[-] resetPinSlot статусы FAILED\n";
} else {
    echo "[+] resetPinSlot перевёл active/paid -> expired и pending_payment -> cancelled OK\n";
}

if (count($mockMax->unpinCalls) !== 1) {
    $errors[] = "resetPinSlot должен вызвать MaxApiClient::unpinMessage один раз";
    echo "[-] resetPinSlot unpinMessage FAILED\n";
} else {
    echo "[+] resetPinSlot вызвал unpinMessage OK\n";
}

// Проверка устойчивости при ошибке unpinMessage
$mockDb->ads = [
    604 => ['id' => 604, 'pin_status' => 'active', 'pinned_message_id' => 'mid_604'],
];
$mockMax->throwOnUnpin = true;
$resetSafe = $pinService->resetPinSlot($mockMax, $mockDb);
if (($resetSafe['reset_count'] ?? 0) !== 1 || ($mockDb->ads[604]['pin_status'] ?? '') !== 'expired') {
    $errors[] = "resetPinSlot не должен падать при ошибке unpinMessage";
    echo "[-] resetPinSlot устойчивость к ошибке API FAILED\n";
} else {
    echo "[+] resetPinSlot устойчив к ошибке unpinMessage OK\n";
}

echo "\n=== 4. Тест форматирования событий watch_mcp.php ===\n";
$sampleRecords = [
    [
        'timestamp' => '2026-11-27T12:00:00+03:00',
        'ad_id'     => 2841,
        'step'      => 'mcp_tools_discovery',
        'data'      => [
            'source'              => 'live_rpc',
            'endpoint'            => 'https://mcp.yookassa.ru',
            'total_tools_count'   => 7,
            'tools_passed_to_llm' => ['create_payment'],
        ],
    ],
    [
        'timestamp' => '2026-11-27T12:00:01+03:00',
        'ad_id'     => 2841,
        'step'      => 'llm_agent_decision',
        'data'      => [
            'model'          => 'google/gemini-3.5-flash-lite',
            'photos_count'   => 1,
            'duration_ms'    => 950,
            'approved'       => true,
            'tool_call_name' => 'create_payment',
            'tool_call_args' => ['amount' => ['value' => '100.00', 'currency' => 'RUB']],
        ],
    ],
    [
        'timestamp' => '2026-11-27T12:00:02+03:00',
        'ad_id'     => 2841,
        'step'      => 'mcp_rpc_request',
        'data'      => [
            'endpoint'  => 'https://mcp.yookassa.ru',
            'method'    => 'tools/call',
            'tool_name' => 'create_payment',
            'headers'   => ['Authorization: Bearer ***MASKED***'],
        ],
    ],
    [
        'timestamp' => '2026-11-27T12:00:03+03:00',
        'ad_id'     => 2841,
        'step'      => 'mcp_rpc_response',
        'data'      => [
            'http_code'        => 200,
            'duration_ms'      => 280,
            'success'          => true,
            'payment_id'       => '2ebb8377-000f-5000-8000-1c8888b5a034',
            'confirmation_url' => 'https://yoomoney.ru/checkout/payments/v2/contract?orderId=123',
        ],
    ],
    [
        'timestamp' => '2026-11-27T12:00:10+03:00',
        'ad_id'     => 2841,
        'step'      => 'mcp_payment_verify',
        'data'      => [
            'mcp_payment_id' => '2ebb8377-000f-5000-8000-1c8888b5a034',
            'rpc_method'     => 'tools/call -> get_payment',
            'http_code'      => 200,
            'duration_ms'    => 210,
            'status'         => 'succeeded',
        ],
    ],
];

$expectedSubstrings = [
    'MCP TOOLS DISCOVERY',
    'LLM AGENT DECISION',
    'MCP RPC REQUEST',
    'MCP RPC RESPONSE',
    'MCP PAYMENT VERIFY',
];

foreach ($sampleRecords as $idx => $rec) {
    $lineJson = json_encode($rec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $formatted = formatMcpTraceLine($lineJson, false);
    if ($formatted === null || !str_contains($formatted, $expectedSubstrings[$idx])) {
        $errors[] = "Некорректное форматирование шага {$rec['step']} в watch_mcp.php";
        echo "[-] formatMcpTraceLine({$rec['step']}) FAILED\n";
    } else {
        echo "[+] formatMcpTraceLine({$rec['step']}) OK\n";
    }
}

if (formatMcpTraceLine('invalid json {', false) !== null || formatMcpTraceLine('   ', false) !== null) {
    $errors[] = "formatMcpTraceLine должен возвращать null на пустые или битые строки";
    echo "[-] formatMcpTraceLine обработка битого JSON FAILED\n";
} else {
    echo "[+] formatMcpTraceLine обработка пустых и битых строк OK\n";
}

@unlink($tempTraceFile);

echo "\n=== Итог тестирования ===\n";
if (!empty($errors)) {
    foreach ($errors as $err) {
        echo "ERROR: {$err}\n";
    }
    exit(1);
}

echo "ALL TESTS PASSED!\n";
exit(0);
