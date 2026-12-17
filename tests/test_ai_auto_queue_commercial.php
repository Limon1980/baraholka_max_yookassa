<?php
/**
 * tests/test_ai_auto_queue_commercial.php
 * Автономный тест автоматического добавления в очередь коммерческих объявлений (Задача 31).
 * Работает без config.php и без локальной MySQL (с моками Db, MaxApiClient, OpenRouterClient, YooKassaClient).
 */

$workerMode = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--worker=')) {
        $workerMode = substr($arg, 9);
    }
}

if ($workerMode === null) {
    echo "====================================================================\n";
    echo "  ТЕСТИРОВАНИЕ АВТО-ОЧЕРЕДИ КОММЕРЧЕСКИХ ОБЪЯВЛЕНИЙ (Задача 31)\n";
    echo "====================================================================\n\n";

    $totalChecks = 0;
    $passedChecks = 0;
    $errors = [];

    $assert = function (bool $cond, string $title, ?string $detail = null) use (&$totalChecks, &$passedChecks, &$errors): void {
        $totalChecks++;
        if ($cond) {
            $passedChecks++;
            echo "  [PASS] {$title}\n";
        } else {
            $msg = "FAIL: {$title}" . ($detail ? " ({$detail})" : "");
            $errors[] = $msg;
            echo "  [-] {$msg}\n";
        }
    };

    // 1. Проверка константы по умолчанию в config.sample.php
    echo "--- 1. Проверка константы AI_AUTO_QUEUE_COMMERCIAL в config.sample.php ---\n";
    $samplePath = addslashes(__DIR__ . '/../config.sample.php');
    $cmdSample = PHP_BINARY . ' -r "require \'' . $samplePath . '\'; echo json_encode([\'has_flag\' => defined(\'AI_AUTO_QUEUE_COMMERCIAL\'), \'flag\' => AI_AUTO_QUEUE_COMMERCIAL]);"';
    $sampleRes = json_decode((string)shell_exec($cmdSample), true);

    $assert(is_array($sampleRes) && !empty($sampleRes['has_flag']), "Константа AI_AUTO_QUEUE_COMMERCIAL объявлена в config.sample.php");
    $assert(($sampleRes['flag'] ?? null) === false, "AI_AUTO_QUEUE_COMMERCIAL по умолчанию равна false");

    // 2. Запуск воркеров
    foreach (['comm_on', 'comm_off', 'comm_paid_priority'] as $mode) {
        $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --worker=' . $mode;
        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);
        foreach ($output as $line) {
            echo $line . "\n";
        }
        $assert($exitCode === 0, "Воркер сценариев '{$mode}' завершился без ошибок (exit={$exitCode})");
    }

    echo "\n====================================================================\n";
    echo "ИТОГ: Проверок координатора: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
    if (empty($errors)) {
        echo "🎉 ВСЕ ПРОВЕРКИ АВТО-ОЧЕРЕДИ КОММЕРЧЕСКИХ ОБЪЯВЛЕНИЙ ПРОЙДЕНЫ УСПЕШНО!\n";
        exit(0);
    }
    exit(1);
}

// === РЕЖИМ ВОРКЕРА ===
define('MAX_API_URL', 'https://platform-api.max.ru');
define('MAX_BOT_TOKEN', 'test_bot_token');
define('MAX_CHANNEL_ID', '-100123456');
define('MAX_ADMIN_USER_ID', '999000');
define('OPENROUTER_API_KEY', 'test_openrouter_key');
define('OPENROUTER_MODEL', 'google/gemini-2.5-flash-lite');
define('OPENROUTER_PROXY', '');
define('OPENROUTER_MAX_RETRIES', 1);
define('OPENROUTER_RETRY_DELAY_MS', 0);
define('AI_MODERATION_ENABLED', $workerMode === 'comm_paid_priority');
define('AI_ADVISORY_MODE', false);
define('AI_AUTO_QUEUE_FREE', false);
define('AI_AUTO_QUEUE_COMMERCIAL', $workerMode !== 'comm_off');
define('AI_AUTO_QUEUE_MIN_CONFIDENCE', 0.80);
define('YOOKASSA_ENABLED', $workerMode === 'comm_paid_priority');
define('YOOKASSA_TEST_MODE', true);
define('YOOKASSA_FORCE_SBP', false);
define('YOOKASSA_SHOP_ID', '123456');
define('YOOKASSA_SECRET_KEY', 'test_secret');
define('YOOKASSA_TEST_SHOP_ID', '123456');
define('YOOKASSA_TEST_SECRET_KEY', 'test_secret');
define('YOOKASSA_RETURN_URL', 'https://max.ru');
define('YOOKASSA_RECEIPT_EMAIL', 'receipt@example.com');
define('AD_COMMERCIAL_PRICE', 50.00);
define('LOG_DIR', __DIR__ . '/../logs/');

require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../classes/YooKassaClient.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../bot_handler.php';

class CommQueueMockDb extends Db {
    public array $ads = [];
    public array $photos = [];
    public array $queue = [];
    public array $savedAdminCards = [];
    public array $savedVerdicts = [];
    public array $savedPayments = [];

    public function __construct() {}
    protected function connect(): void {}
    public function isConnected(): bool { return true; }
    public function query(string $sql, array $params = []): array { return []; }
    public function execute(string $sql, array $params = []): bool { return true; }

    public function getAdInfo(int $id): ?array {
        return $this->ads[$id] ?? null;
    }

    public function getAdPhotos(int $ad_id): array {
        return $this->photos[$ad_id] ?? [];
    }

    public function setAdModeration(int $id, int $moder, int $post = 0, ?string $publishedAt = null): bool {
        if (isset($this->ads[$id])) {
            $this->ads[$id]['moder'] = $moder;
            $this->ads[$id]['post'] = $post;
        }
        return true;
    }

    public function clearUserCommand(string|int $chat_id): void {}

    public function saveAiVerdict(int $adId, string $verdict, ?string $comment = null, ?float $confidence = null): void {
        $this->savedVerdicts[] = ['ad_id' => $adId, 'verdict' => $verdict, 'confidence' => $confidence];
        if (isset($this->ads[$adId])) {
            $this->ads[$adId]['ai_verdict'] = $verdict;
            $this->ads[$adId]['ai_comment'] = $comment;
            $this->ads[$adId]['ai_confidence'] = $confidence;
        }
    }

    public function isInQueue(int $adId): bool {
        return in_array($adId, $this->queue, true);
    }

    public function addToQueue(int $adId): bool {
        if (!$this->isInQueue($adId)) {
            $this->queue[] = $adId;
        }
        return true;
    }

    public function getQueuePosition(int $adId): int {
        $idx = array_search($adId, $this->queue, true);
        return $idx === false ? 0 : ($idx + 1);
    }

    public function getUserAdStats(string|int $chatId): array {
        return ['count_3days' => 1, 'count_total' => 2];
    }

    public function saveAdminCardMessageId(int $postId, string $messageId): bool {
        $this->savedAdminCards[$postId] = $messageId;
        return true;
    }

    public function saveYookassaPayment(int $adId, string $paymentId, string $paymentUrl): void {
        $this->savedPayments[$adId] = ['payment_id' => $paymentId, 'confirmation_url' => $paymentUrl];
    }
}

class CommQueueMockMaxClient extends MaxApiClient {
    public array $sentMessages = [];
    public array $editedMessages = [];
    public array $answers = [];
    private int $midCounter = 200;

    public function __construct() {}

    public function sendAnswer(string $callbackId, string $notification = '', array|bool|null $updatedMessage = null): array {
        $this->answers[] = ['callback_id' => $callbackId, 'text' => $notification];
        return ['ok' => true];
    }

    public function sendMessage(
        int|string $target,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true,
        bool $isChat = false
    ): array {
        $this->midCounter++;
        $mid = 'mid_' . $this->midCounter;
        $this->sentMessages[] = [
            'chat_id'  => (string)$target,
            'text'     => $text,
            'keyboard' => $keyboard,
            'mid'      => $mid,
        ];
        return [
            'ok'   => true,
            'data' => ['message' => ['body' => ['mid' => $mid]]],
        ];
    }

    public function editMessage(
        string $messageId,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html'
    ): array {
        $this->editedMessages[] = [
            'message_id' => $messageId,
            'text'       => $text,
            'keyboard'   => $keyboard,
        ];
        return ['ok' => true];
    }
}

$wTotal = 0;
$wPassed = 0;
$wErrors = [];

$wAssert = function (bool $cond, string $title, ?string $detail = null) use (&$wTotal, &$wPassed, &$wErrors): void {
    $wTotal++;
    if ($cond) {
        $wPassed++;
        echo "  [PASS] {$title}\n";
    } else {
        $msg = "FAIL: {$title}" . ($detail ? " ({$detail})" : "");
        $wErrors[] = $msg;
        echo "  [-] {$msg}\n";
    }
};

$makeAd = function (int $id): array {
    return [
        'id'        => $id,
        'chat_id'   => '100500',
        'firstname' => 'Бизнес',
        'lastname'  => 'Тест',
        'username'  => 'biz_user',
        'phone'     => '+79182223344',
        'text'      => 'Профессиональный ремонт холодильников и стиральных машин в Анапе с гарантией.',
        'date'      => '2026-12-17 12:00:00',
        'moder'     => 0,
        'post'      => 0,
        'pay_status'=> 0,
        'pin_status'=> 'none',
    ];
};

$mockAiJson = function (array $payload): callable {
    return function () use ($payload): array {
        $resp = json_encode([
            'choices' => [
                [
                    'message' => [
                        'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    ],
                ],
            ],
        ]);
        return [$resp, 0, '', 200];
    };
};

if ($workerMode === 'comm_on') {
    // Сценарий 1: AI_AUTO_QUEUE_COMMERCIAL=true, AI_MODERATION_ENABLED=false, verdict='commercial', confidence=0.90
    echo "\n--- 2. Сценарий 1: AI_AUTO_QUEUE_COMMERCIAL=true, verdict='commercial', confidence=0.90 ---\n";
    $db1 = new CommQueueMockDb();
    $db1->ads[201] = $makeAd(201);
    $client1 = new CommQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'commercial',
        'is_safe'    => true,
        'confidence' => 0.90,
        'category'   => 'services',
        'reason'     => 'Платные услуги по ремонту техники',
    ]));

    processFreeAdSubmission(201, '100500', $db1, $client1, 'cb_201', 'msg_user_201');

    $wAssert($db1->isInQueue(201), "Коммерческое объявление #201 добавлено в очередь");
    $wAssert(count($client1->editedMessages) === 1, "Пользователю обновлено сообщение с позицией в очереди");
    $userText = $client1->editedMessages[0]['text'] ?? '';
    $wAssert(str_contains($userText, 'добавлено в очередь на публикацию') && str_contains($userText, 'Позиция в очереди:</b> 1'), "Текст пользователю содержит позицию в очереди (1)");

    $adminMsgs1 = array_values(array_filter($client1->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(count($adminMsgs1) === 1, "Админу отправлена 1 карточка");
    $adminCard1 = $adminMsgs1[0] ?? [];
    $wAssert(str_contains($adminCard1['text'] ?? '', 'В ОЧЕРЕДИ НА ПУБЛИКАЦИЮ (#201)'), "Карточка админа имеет статус 'queue'");
    $wAssert(str_contains($adminCard1['text'] ?? '', 'КОММЕРЦИЯ'), "В карточке админа указан вердикт КОММЕРЦИЯ");
    $wAssert(($adminCard1['keyboard'] ?? []) === getMaxAdminQueueCardKeyboard(201), "Клавиатура админа соответствует getMaxAdminQueueCardKeyboard(201)");

    // Сценарий 2: verdict='commercial', confidence=0.50 -> ручная модерация
    echo "\n--- 3. Сценарий 2: AI_AUTO_QUEUE_COMMERCIAL=true, verdict='commercial', confidence=0.50 ---\n";
    $db2 = new CommQueueMockDb();
    $db2->ads[202] = $makeAd(202);
    $client2 = new CommQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'commercial',
        'is_safe'    => true,
        'confidence' => 0.50,
        'category'   => 'services',
        'reason'     => 'Неуверенная классификация',
    ]));

    processFreeAdSubmission(202, '100500', $db2, $client2, null, 'msg_user_202');

    $wAssert(!$db2->isInQueue(202), "Объявление #202 при confidence=0.50 НЕ добавлено в очередь");
    $adminMsgs2 = array_values(array_filter($client2->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs2[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#202)'), "Объявление #202 ушло на ручную модерацию");

    // Сценарий 3: verdict='banned' -> в очередь НЕ попадает
    echo "\n--- 4. Сценарий 3: AI_AUTO_QUEUE_COMMERCIAL=true, verdict='banned' ---\n";
    $db3 = new CommQueueMockDb();
    $db3->ads[203] = $makeAd(203);
    $client3 = new CommQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'banned',
        'is_safe'    => false,
        'confidence' => 0.99,
        'category'   => 'prohibited',
        'reason'     => 'Запрещённый контент',
    ]));

    processFreeAdSubmission(203, '100500', $db3, $client3, null, 'msg_user_203');

    $wAssert(!$db3->isInQueue(203), "Запрещённое объявление #203 НЕ добавлено в очередь");
    $adminMsgs3 = array_values(array_filter($client3->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs3[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#203)'), "Запрещённое объявление #203 ушло на ручную модерацию");

} elseif ($workerMode === 'comm_off') {
    // Сценарий 4: AI_AUTO_QUEUE_COMMERCIAL=false -> коммерция в очередь не попадает
    echo "\n--- 5. Сценарий 4: AI_AUTO_QUEUE_COMMERCIAL=false (обратная совместимость) ---\n";
    $db4 = new CommQueueMockDb();
    $db4->ads[204] = $makeAd(204);
    $client4 = new CommQueueMockMaxClient();

    $aiCalled = false;
    OpenRouterClient::setGlobalMockExecutor(function () use (&$aiCalled): array {
        $aiCalled = true;
        return ['', 0, '', 200];
    });

    processFreeAdSubmission(204, '100500', $db4, $client4, null, 'msg_user_204');

    $wAssert(!$aiCalled, "При выключенных флагах ИИ-анализ не вызывается");
    $wAssert(!$db4->isInQueue(204), "Объявление #204 НЕ добавлено в очередь");
    $adminMsgs4 = array_values(array_filter($client4->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs4[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#204)'), "Админу отправлена стандартная карточка модерации");

} else {
    // Сценарий 5: AI_MODERATION_ENABLED=true, YOOKASSA_ENABLED=true, AI_AUTO_QUEUE_COMMERCIAL=true -> приоритет ЮKassa
    echo "\n--- 6. Сценарий 5: AI_MODERATION_ENABLED=true + YOOKASSA_ENABLED=true -> приоритет ЮKassa ---\n";
    $db5 = new CommQueueMockDb();
    $db5->ads[205] = $makeAd(205);
    $client5 = new CommQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'commercial',
        'is_safe'    => true,
        'confidence' => 0.95,
        'category'   => 'services',
        'reason'     => 'Коммерческая услуга',
    ]));

    YooKassaClient::setGlobalMockExecutor(function (): array {
        return [
            json_encode([
                'id' => 'pay_test_205',
                'status' => 'pending',
                'confirmation' => [
                    'confirmation_url' => 'https://yookassa.ru/checkout/payments/pay_test_205',
                ],
            ]),
            0,
            '',
            200,
        ];
    });

    processFreeAdSubmission(205, '100500', $db5, $client5, null, 'msg_user_205');

    $wAssert(!$db5->isInQueue(205), "При платном режиме коммерческое объявление #205 НЕ попадает в бесплатную авто-очередь");
    $wAssert(isset($db5->savedPayments[205]), "Создан и сохранён платёж ЮKassa для объявления #205");
    $userPayText = $client5->editedMessages[0]['text'] ?? '';
    $wAssert(str_contains($userPayText, 'определено как коммерческое') && str_contains($userPayText, '50 ₽'), "Пользователю отправлен счёт ЮKassa на оплату");
}

OpenRouterClient::setGlobalMockExecutor(null);
YooKassaClient::setGlobalMockExecutor(null);
echo "  Итог воркера ({$workerMode}): {$wPassed}/{$wTotal}\n";
exit(empty($wErrors) ? 0 : 1);
