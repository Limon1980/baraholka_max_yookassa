<?php
/**
 * tests/test_stage_1_migration_and_db.php
 * Автономный тест Этапа 1 (Миграция БД и методы Db.php) для задачи 10:
 * 
 * 1. Проверка файлов миграции: migrations/10_payment_and_ai_fields.sql и scripts/migrate_10.php.
 * 2. Проверка сигнатур и типов новых методов в classes/Db.php через Reflection.
 * 3. Функциональный мок-тест методов Db.php (saveAiVerdict, saveYookassaPayment, setAdPaymentStatus, getAdByYookassaPaymentId).
 * 4. Проверка идемпотентности и логики проверок колонок/индексов мигратора.
 */

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertTest(bool $condition, string $message, ?string $detail = null): void {
    global $totalChecks, $passedChecks, $errors;
    $totalChecks++;
    if ($condition) {
        $passedChecks++;
        echo "  [PASS] {$message}\n";
    } else {
        $err = "[-] FAIL: {$message}" . ($detail ? " ({$detail})" : "");
        $errors[] = $err;
        echo "  {$err}\n";
    }
}

echo "====================================================================\n";
echo "  ТЕСТИРОВАНИЕ ЭТАПА 1: МИГРАЦИЯ БД И МЕТОДЫ Db.php\n";
echo "====================================================================\n\n";

// --- БЛОК 1: Проверка файлов и SQL ---
echo "--- 1. Проверка файлов миграции ---\n";

$sqlFile = __DIR__ . '/../migrations/10_payment_and_ai_fields.sql';
assertTest(file_exists($sqlFile), "Файл миграции migrations/10_payment_and_ai_fields.sql существует");
$sqlContent = file_get_contents($sqlFile);
assertTest(str_contains($sqlContent, 'ai_verdict'), "SQL содержит поле ai_verdict");
assertTest(str_contains($sqlContent, 'ai_comment'), "SQL содержит поле ai_comment");
assertTest(str_contains($sqlContent, 'ai_confidence'), "SQL содержит поле ai_confidence");
assertTest(str_contains($sqlContent, 'yookassa_payment_id'), "SQL содержит поле yookassa_payment_id");
assertTest(str_contains($sqlContent, 'yookassa_payment_url'), "SQL содержит поле yookassa_payment_url");
assertTest(str_contains($sqlContent, 'idx_ai_verdict'), "SQL содержит индекс idx_ai_verdict");
assertTest(str_contains($sqlContent, 'idx_yookassa_payment'), "SQL содержит индекс idx_yookassa_payment");

$scriptFile = __DIR__ . '/../scripts/migrate_10.php';
assertTest(file_exists($scriptFile), "Скрипт scripts/migrate_10.php существует");
$scriptContent = file_get_contents($scriptFile);
assertTest(str_contains($scriptContent, 'columnExists'), "scripts/migrate_10.php содержит проверку columnExists");
assertTest(str_contains($scriptContent, 'indexExists'), "scripts/migrate_10.php содержит проверку indexExists");
assertTest(str_contains($scriptContent, 'information_schema'), "scripts/migrate_10.php проверяет information_schema");

// --- БЛОК 2: Reflection методов в Db.php ---
echo "\n--- 2. Reflection проверка методов classes/Db.php ---\n";

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

$reflector = new ReflectionClass('Db');

// Метод 1: saveAiVerdict(int $adId, string $verdict, ?string $comment, ?float $confidence): void
assertTest($reflector->hasMethod('saveAiVerdict'), "Метод Db::saveAiVerdict существует");
if ($reflector->hasMethod('saveAiVerdict')) {
    $m = $reflector->getMethod('saveAiVerdict');
    $params = $m->getParameters();
    assertTest(count($params) === 4, "saveAiVerdict имеет ровно 4 параметра");
    assertTest(isset($params[0]) && $params[0]->getName() === 'adId', "Параметр 1: adId");
    assertTest(isset($params[1]) && $params[1]->getName() === 'verdict', "Параметр 2: verdict");
    assertTest(isset($params[2]) && $params[2]->getName() === 'comment' && $params[2]->allowsNull(), "Параметр 3: ?comment (nullable)");
    assertTest(isset($params[3]) && $params[3]->getName() === 'confidence' && $params[3]->allowsNull(), "Параметр 4: ?confidence (nullable)");
    assertTest($m->getReturnType() && $m->getReturnType()->getName() === 'void', "saveAiVerdict возвращает void");
}

// Метод 2: saveYookassaPayment(int $adId, string $paymentId, string $paymentUrl): void
assertTest($reflector->hasMethod('saveYookassaPayment'), "Метод Db::saveYookassaPayment существует");
if ($reflector->hasMethod('saveYookassaPayment')) {
    $m = $reflector->getMethod('saveYookassaPayment');
    $params = $m->getParameters();
    assertTest(count($params) === 3, "saveYookassaPayment имеет ровно 3 параметра");
    assertTest(isset($params[0]) && $params[0]->getName() === 'adId', "Параметр 1: adId");
    assertTest(isset($params[1]) && $params[1]->getName() === 'paymentId', "Параметр 2: paymentId");
    assertTest(isset($params[2]) && $params[2]->getName() === 'paymentUrl', "Параметр 3: paymentUrl");
    assertTest($m->getReturnType() && $m->getReturnType()->getName() === 'void', "saveYookassaPayment возвращает void");
}

// Метод 3: setAdPaymentStatus(int $adId, int $payStatus, string $payType = 'commercial_paid'): void
assertTest($reflector->hasMethod('setAdPaymentStatus'), "Метод Db::setAdPaymentStatus существует");
if ($reflector->hasMethod('setAdPaymentStatus')) {
    $m = $reflector->getMethod('setAdPaymentStatus');
    $params = $m->getParameters();
    assertTest(count($params) === 3, "setAdPaymentStatus имеет 3 параметра");
    assertTest(isset($params[0]) && $params[0]->getName() === 'adId', "Параметр 1: adId");
    assertTest(isset($params[1]) && $params[1]->getName() === 'payStatus', "Параметр 2: payStatus");
    assertTest(isset($params[2]) && $params[2]->getName() === 'payType' && $params[2]->isDefaultValueAvailable(), "Параметр 3: payType со значением по умолчанию");
    assertTest(isset($params[2]) && $params[2]->getDefaultValue() === 'commercial_paid', "Дефолтное значение payType = 'commercial_paid'");
    assertTest($m->getReturnType() && $m->getReturnType()->getName() === 'void', "setAdPaymentStatus возвращает void");
}

// Метод 4: getAdByYookassaPaymentId(string $paymentId): ?array
assertTest($reflector->hasMethod('getAdByYookassaPaymentId'), "Метод Db::getAdByYookassaPaymentId существует");
if ($reflector->hasMethod('getAdByYookassaPaymentId')) {
    $m = $reflector->getMethod('getAdByYookassaPaymentId');
    $params = $m->getParameters();
    assertTest(count($params) === 1, "getAdByYookassaPaymentId имеет 1 параметр");
    assertTest(isset($params[0]) && $params[0]->getName() === 'paymentId', "Параметр 1: paymentId");
    $retType = $m->getReturnType();
    assertTest($retType && $retType->getName() === 'array' && $retType->allowsNull(), "getAdByYookassaPaymentId возвращает ?array");
}

// --- БЛОК 3: Функциональный тест выполнения SQL через Mock-объект ---
echo "\n--- 3. Функциональный мок-тест выполнения запросов Db ---\n";

class MockPDOStatement {
    public string $sql;
    public array $params = [];
    public array $mockData = [];

    public function __construct(string $sql, array $mockData = []) {
        $this->sql = $sql;
        $this->mockData = $mockData;
    }

    public function execute(?array $params = null): bool {
        if ($params !== null) {
            $this->params = $params;
        }
        return true;
    }

    public function fetchAll(int $mode = PDO::FETCH_ASSOC): array {
        return $this->mockData;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT): mixed {
        return $this->mockData[0] ?? false;
    }

    public function fetchColumn(int $column = 0): mixed {
        return !empty($this->mockData);
    }
}

class MockPDO extends PDO {
    public array $executedQueries = [];
    public ?MockPDOStatement $lastStatement = null;
    public array $mockFetchResult = [];

    public function __construct() {
        // Не вызываем parent::__construct(), чтобы не подключаться к реальному серверу
    }

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): MockPDOStatement {
        $stmt = new MockPDOStatement($query, $this->mockFetchResult);
        $this->lastStatement = $stmt;
        $this->executedQueries[] = &$stmt;
        return $stmt;
    }

    public function exec(string $statement): int|false {
        $this->executedQueries[] = $statement;
        return 1;
    }
}

class TestableDb extends Db {
    public MockPDO $mockPdo;

    public function __construct() {
        $this->mockPdo = new MockPDO();
        $this->dbh = $this->mockPdo;
        $reflection = new ReflectionProperty('Db', 'connected');
        $reflection->setValue($this, true);
    }

    protected function connect(): void {
        // Ничего не делаем, mock уже установлен
    }
}

$testDb = new TestableDb();

// 3.1 Тест saveAiVerdict
$testDb->saveAiVerdict(42, 'commercial', 'Ремонт бытовой техники', 0.94);
$lastStmt = $testDb->mockPdo->lastStatement;
assertTest($lastStmt !== null, "Запрос saveAiVerdict выполнен");
assertTest(str_contains($lastStmt->sql, 'UPDATE base_baraholka'), "saveAiVerdict генерирует UPDATE base_baraholka");
assertTest(str_contains($lastStmt->sql, 'ai_verdict = :verdict'), "saveAiVerdict обновляет ai_verdict");
assertTest(str_contains($lastStmt->sql, 'ai_comment = :comment'), "saveAiVerdict обновляет ai_comment");
assertTest(str_contains($lastStmt->sql, 'ai_confidence = :confidence'), "saveAiVerdict обновляет ai_confidence");
assertTest($lastStmt->params[':id'] === 42, "saveAiVerdict передает корректный :id");
assertTest($lastStmt->params[':verdict'] === 'commercial', "saveAiVerdict передает корректный :verdict");
assertTest($lastStmt->params[':comment'] === 'Ремонт бытовой техники', "saveAiVerdict передает корректный :comment");
assertTest($lastStmt->params[':confidence'] === 0.94, "saveAiVerdict передает корректный :confidence");

// 3.2 Тест saveYookassaPayment
$testDb->saveYookassaPayment(42, '2d95b542-000f-5000-8000-1c60980ba981', 'https://yookassa.ru/checkout/payments/2d95b542');
$lastStmt = $testDb->mockPdo->lastStatement;
assertTest(str_contains($lastStmt->sql, 'yookassa_payment_id = :payment_id'), "saveYookassaPayment обновляет yookassa_payment_id");
assertTest(str_contains($lastStmt->sql, 'yookassa_payment_url = :payment_url'), "saveYookassaPayment обновляет yookassa_payment_url");
assertTest($lastStmt->params[':id'] === 42, "saveYookassaPayment передает корректный :id");
assertTest($lastStmt->params[':payment_id'] === '2d95b542-000f-5000-8000-1c60980ba981', "saveYookassaPayment передает корректный :payment_id");
assertTest($lastStmt->params[':payment_url'] === 'https://yookassa.ru/checkout/payments/2d95b542', "saveYookassaPayment передает корректный :payment_url");

// 3.3 Тест setAdPaymentStatus
$testDb->setAdPaymentStatus(42, 1, 'commercial_paid');
$lastStmt = $testDb->mockPdo->lastStatement;
assertTest(str_contains($lastStmt->sql, 'pay_status = :pay_status'), "setAdPaymentStatus обновляет pay_status");
assertTest(str_contains($lastStmt->sql, 'pay_type = :pay_type'), "setAdPaymentStatus обновляет pay_type");
assertTest($lastStmt->params[':id'] === 42, "setAdPaymentStatus передает :id");
assertTest($lastStmt->params[':pay_status'] === 1, "setAdPaymentStatus передает pay_status = 1");
assertTest($lastStmt->params[':pay_type'] === 'commercial_paid', "setAdPaymentStatus передает pay_type = 'commercial_paid'");

// 3.4 Тест getAdByYookassaPaymentId
$testDb->mockPdo->mockFetchResult = [
    [
        'id'                  => 42,
        'chat_id'             => '12345678',
        'text'                => 'Продам трактор',
        'pay_status'          => 0,
        'yookassa_payment_id' => '2d95b542-000f-5000-8000-1c60980ba981',
    ]
];
$ad = $testDb->getAdByYookassaPaymentId('2d95b542-000f-5000-8000-1c60980ba981');
$lastStmt = $testDb->mockPdo->lastStatement;
assertTest(str_contains($lastStmt->sql, 'SELECT * FROM base_baraholka'), "getAdByYookassaPaymentId читает из base_baraholka");
assertTest(str_contains($lastStmt->sql, 'yookassa_payment_id = :payment_id'), "getAdByYookassaPaymentId фильтрует по yookassa_payment_id");
assertTest($ad !== null && $ad['id'] === 42, "getAdByYookassaPaymentId корректно возвращает найденную запись");

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ТЕСТЫ ЭТАПА 1 ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
