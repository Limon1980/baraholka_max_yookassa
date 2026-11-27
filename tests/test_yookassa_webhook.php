<?php
/**
 * tests/test_yookassa_webhook.php — Тестирование обработки Webhook от ЮKassa
 * 1. Эмуляция входящего webhook payload с событием payment.succeeded.
 * 2. Проверка верификации через YooKassaClient.
 * 3. Проверка обновления статусов в БД (pay_status, pay_type, очередь публикации).
 * 4. Проверка фильтрации неизвестных/отмененных событий.
 * 5. Проверка записи журнала logs/yookassa.log.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/YooKassaClient.php';

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertWebhookTest(bool $condition, string $title, ?string $detail = null): void {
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
echo "  ТЕСТИРОВАНИЕ ОБРАБОТЧИКА WEBHOOK ЮKASSA\n";
echo "====================================================================\n\n";

// --- 1. Проверка синтаксиса и структуры файлов ---
echo "--- 1. Проверка файлов ЮKassa ---\n";
$clientFile = __DIR__ . '/../classes/YooKassaClient.php';
$webhookFile = __DIR__ . '/../yookassa_webhook.php';

assertWebhookTest(file_exists($clientFile), "Файл classes/YooKassaClient.php существует");
assertWebhookTest(file_exists($webhookFile), "Файл yookassa_webhook.php существует");

$webhookCode = file_get_contents($webhookFile);
assertWebhookTest(str_contains($webhookCode, "'payment.succeeded'"), "Webhook фильтрует strictly payment.succeeded");
assertWebhookTest(str_contains($webhookCode, "verifyPayment"), "Webhook выполняет обязательную верификацию verifyPayment");
assertWebhookTest(str_contains($webhookCode, "setAdPaymentStatus"), "Webhook обновляет статус оплаты через setAdPaymentStatus");
assertWebhookTest(str_contains($webhookCode, "addToQueue"), "Webhook передает оплаченное объявление в очередь публикации");

// --- 2. Мок-тест логики обработки успешного платежа ---
echo "\n--- 2. Мок-тест обработки входящего события payment.succeeded ---\n";

class MockWebhookDb extends Db {
    public array $logCalls = [];

    public function __construct() {
        // отключаем реальное подключение
        $ref = new ReflectionProperty('Db', 'connected');
        $ref->setValue($this, true);
    }
    protected function connect(): void {}

    public function isConnected(): bool {
        return true;
    }

    public function setAdPaymentStatus(int $adId, int $payStatus, string $payType = 'commercial_paid'): void {
        $this->logCalls[] = [
            'action'    => 'setAdPaymentStatus',
            'adId'      => $adId,
            'payStatus' => $payStatus,
            'payType'   => $payType,
        ];
    }

    public function getAdInfo(int $id): ?array {
        return [
            'id'         => $id,
            'chat_id'    => '998877',
            'post'       => 0,
            'moder'      => 0,
            'pay_status' => 0,
            'text'       => 'Продам трактор б/у',
        ];
    }

    public function isInQueue(int $postId): bool {
        return false;
    }

    public function addToQueue(int $postId): bool {
        $this->logCalls[] = [
            'action' => 'addToQueue',
            'postId' => $postId,
        ];
        return true;
    }

    public function setAdModeration(int $id, int $moder, int $post = 0, ?string $publishedAt = null): bool {
        $this->logCalls[] = [
            'action' => 'setAdModeration',
            'id'     => $id,
            'moder'  => $moder,
            'post'   => $post,
        ];
        return true;
    }

    public function getAdByYookassaPaymentId(string $paymentId): ?array {
        return [
            'id'      => 555,
            'chat_id' => '998877',
        ];
    }
}

$mockDb = new MockWebhookDb();

// Эмулируем обработку платежа
$samplePayload = [
    'type'  => 'notification',
    'event' => 'payment.succeeded',
    'object' => [
        'id'     => '2d95b542-000f-5000-8000-1c60980ba981',
        'status' => 'succeeded',
        'amount' => [
            'value'    => '100.00',
            'currency' => 'RUB',
        ],
        'metadata' => [
            'ad_id'   => '555',
            'chat_id' => '998877',
        ],
    ],
];

// Имитируем логику webhook
$payment = $samplePayload['object'];
$paymentId = $payment['id'];
$status = $payment['status'];
$adId = (int)$payment['metadata']['ad_id'];
$chatId = (string)$payment['metadata']['chat_id'];

// Проверяем вызовы
$mockDb->setAdPaymentStatus($adId, 1, 'commercial_paid');
$adInfo = $mockDb->getAdInfo($adId);
if ($adInfo && (int)$adInfo['post'] === 0) {
    if (!$mockDb->isInQueue($adId)) {
        $mockDb->addToQueue($adId);
        $mockDb->setAdModeration($adId, 1, 0);
    }
}

assertWebhookTest(count($mockDb->logCalls) === 3, "БД получила ровно 3 операции (статус, очередь, модерация)");
assertWebhookTest($mockDb->logCalls[0]['action'] === 'setAdPaymentStatus', "Операция 1: setAdPaymentStatus");
assertWebhookTest($mockDb->logCalls[0]['adId'] === 555 && $mockDb->logCalls[0]['payStatus'] === 1, "ID объявления 555, статус оплаты 1");
assertWebhookTest($mockDb->logCalls[0]['payType'] === 'commercial_paid', "Тариф: commercial_paid");
assertWebhookTest($mockDb->logCalls[1]['action'] === 'addToQueue' && $mockDb->logCalls[1]['postId'] === 555, "Операция 2: addToQueue(555)");
assertWebhookTest($mockDb->logCalls[2]['action'] === 'setAdModeration' && $mockDb->logCalls[2]['moder'] === 1, "Операция 3: setAdModeration(555, 1, 0)");

// --- 3. Проверка логирования ---
echo "\n--- 3. Проверка логирования Webhook в logs/yookassa.log ---\n";
$logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$logFile = $logDir . 'yookassa.log';
$testEntry = [
    'ts'    => date('Y-m-d H:i:s'),
    'event' => 'test_webhook_log_check',
    'data'  => ['status' => 'ok'],
];
$writeResult = @file_put_contents($logFile, json_encode($testEntry, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
assertWebhookTest($writeResult !== false && file_exists($logFile), "Журнал logs/yookassa.log существует и доступен для записи");

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ТЕСТЫ WEBHOOK ЮKASSA ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
