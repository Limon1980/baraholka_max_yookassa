<?php
/**
 * tests/test_ai_auto_queue_free.php
 * Автономный тест автоматического добавления в очередь обычных объявлений (Задача 30).
 * Работает без config.php и без локальной MySQL (с моками Db, MaxApiClient, OpenRouterClient).
 */

$workerMode = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--worker=')) {
        $workerMode = substr($arg, 9);
    }
}

if ($workerMode === null) {
    echo "====================================================================\n";
    echo "  ТЕСТИРОВАНИЕ АВТО-ОЧЕРЕДИ ОБЫЧНЫХ ОБЪЯВЛЕНИЙ (AI_AUTO_QUEUE_FREE)\n";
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

    // 1. Проверка констант по умолчанию в config.sample.php
    echo "--- 1. Проверка констант в config.sample.php ---\n";
    $samplePath = addslashes(__DIR__ . '/../config.sample.php');
    $cmdSample = PHP_BINARY . ' -r "require \'' . $samplePath . '\'; echo json_encode([\'has_flag\' => defined(\'AI_AUTO_QUEUE_FREE\'), \'flag\' => AI_AUTO_QUEUE_FREE, \'has_conf\' => defined(\'AI_AUTO_QUEUE_MIN_CONFIDENCE\'), \'conf\' => AI_AUTO_QUEUE_MIN_CONFIDENCE]);"';
    $sampleRes = json_decode((string)shell_exec($cmdSample), true);

    $assert(is_array($sampleRes) && !empty($sampleRes['has_flag']), "Константа AI_AUTO_QUEUE_FREE объявлена в config.sample.php");
    $assert(($sampleRes['flag'] ?? null) === false, "AI_AUTO_QUEUE_FREE по умолчанию равна false");
    $assert(is_array($sampleRes) && !empty($sampleRes['has_conf']), "Константа AI_AUTO_QUEUE_MIN_CONFIDENCE объявлена в config.sample.php");
    $assert(abs((float)($sampleRes['conf'] ?? 0) - 0.80) < 0.0001, "AI_AUTO_QUEUE_MIN_CONFIDENCE по умолчанию равна 0.80");

    // 2. Запуск воркеров для сценариев с AI_AUTO_QUEUE_FREE = true и false
    foreach (['auto_queue_on', 'auto_queue_off'] as $mode) {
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
        echo "🎉 ВСЕ ПРОВЕРКИ АВТО-ОЧЕРЕДИ ОБЫЧНЫХ ОБЪЯВЛЕНИЙ ПРОЙДЕНЫ УСПЕШНО!\n";
        exit(0);
    }
    exit(1);
}

// === РЕЖИМ ВОРКЕРА: определяем константы до загрузки config/bot_handler ===
define('MAX_API_URL', 'https://platform-api.max.ru');
define('MAX_BOT_TOKEN', 'test_bot_token');
define('MAX_CHANNEL_ID', '-100123456');
define('MAX_ADMIN_USER_ID', '999000');
define('OPENROUTER_API_KEY', 'test_openrouter_key');
define('OPENROUTER_MODEL', 'google/gemini-2.5-flash-lite');
define('OPENROUTER_PROXY', '');
define('OPENROUTER_MAX_RETRIES', 1);
define('OPENROUTER_RETRY_DELAY_MS', 0);
define('AI_MODERATION_ENABLED', false);
define('AI_ADVISORY_MODE', false);
define('AI_AUTO_QUEUE_FREE', $workerMode === 'auto_queue_on');
define('AI_AUTO_QUEUE_MIN_CONFIDENCE', 0.80);
define('YOOKASSA_ENABLED', false);
define('LOG_DIR', __DIR__ . '/../logs/');

require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../bot_handler.php';

class AutoQueueMockDb extends Db {
    public array $ads = [];
    public array $photos = [];
    public array $queue = [];
    public array $savedAdminCards = [];
    public array $savedVerdicts = [];
    public array $moderationCalls = [];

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
        $this->moderationCalls[] = ['id' => $id, 'moder' => $moder, 'post' => $post];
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
        return ['count_3days' => 1, 'count_total' => 3];
    }

    public function saveAdminCardMessageId(int $postId, string $messageId): bool {
        $this->savedAdminCards[$postId] = $messageId;
        return true;
    }
}

class AutoQueueMockMaxClient extends MaxApiClient {
    public array $sentMessages = [];
    public array $editedMessages = [];
    public array $answers = [];
    private int $midCounter = 100;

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
            'chat_id'     => (string)$target,
            'text'        => $text,
            'keyboard'    => $keyboard,
            'attachments' => $attachments,
            'mid'         => $mid,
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
        'firstname' => 'Тест',
        'lastname'  => 'Юзер',
        'username'  => 'test_user',
        'phone'     => '+79181112233',
        'text'      => 'Продам детский велосипед б/у в хорошем состоянии.',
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

if ($workerMode === 'auto_queue_on') {
    // Сценарий 1: verdict='free', confidence=0.95 -> авто-очередь
    echo "\n--- 2. Сценарий 1: AI_AUTO_QUEUE_FREE=true, verdict='free', confidence=0.95 ---\n";
    $db = new AutoQueueMockDb();
    $db->ads[101] = $makeAd(101);
    $db->photos[101] = [['photo_id' => 'tok_photo_1']];
    $client = new AutoQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'free',
        'is_safe'    => true,
        'confidence' => 0.95,
        'category'   => 'used_goods',
        'reason'     => 'Продажа личной б/у вещи',
    ]));

    processFreeAdSubmission(101, '100500', $db, $client, 'cb_1', 'msg_user_1');

    $wAssert($db->isInQueue(101), "Объявление #101 добавлено в очередь");
    $wAssert(count($client->editedMessages) === 1, "Пользователю обновлено сообщение с позицией в очереди");
    $userText = $client->editedMessages[0]['text'] ?? '';
    $wAssert(str_contains($userText, 'добавлено в очередь на публикацию') && str_contains($userText, 'Позиция в очереди:</b> 1'), "Текст пользователю содержит позицию в очереди (1)");

    $adminMsgs = array_values(array_filter($client->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(count($adminMsgs) === 1, "Админу отправлена 1 карточка");
    $adminCard = $adminMsgs[0] ?? [];
    $wAssert(str_contains($adminCard['text'] ?? '', 'В ОЧЕРЕДИ НА ПУБЛИКАЦИЮ (#101)'), "Карточка админа имеет статус 'queue'");
    $wAssert(isset($db->savedAdminCards[101]), "Сохранен message_id карточки админа");
    $wAssert(($adminCard['keyboard'] ?? []) === getMaxAdminQueueCardKeyboard(101), "Клавиатура админа соответствует getMaxAdminQueueCardKeyboard(101)");

    // Сценарий 2: verdict='free', confidence=0.50 -> ручная модерация
    echo "\n--- 3. Сценарий 2: AI_AUTO_QUEUE_FREE=true, verdict='free', confidence=0.50 (ниже порога) ---\n";
    $db2 = new AutoQueueMockDb();
    $db2->ads[102] = $makeAd(102);
    $client2 = new AutoQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'free',
        'is_safe'    => true,
        'confidence' => 0.50,
        'category'   => 'used_goods',
        'reason'     => 'Низкая уверенность',
    ]));

    processFreeAdSubmission(102, '100500', $db2, $client2, null, 'msg_user_2');

    $wAssert(!$db2->isInQueue(102), "Объявление #102 НЕ добавлено в очередь при confidence=0.50");
    $adminMsgs2 = array_values(array_filter($client2->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs2[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#102)'), "Админу отправлена обычная карточка модерации");

    // Сценарий 3: verdict='commercial', AI_MODERATION_ENABLED=false -> ручная модерация
    echo "\n--- 4. Сценарий 3: AI_AUTO_QUEUE_FREE=true, verdict='commercial' ---\n";
    $db3 = new AutoQueueMockDb();
    $db3->ads[103] = $makeAd(103);
    $client3 = new AutoQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor($mockAiJson([
        'verdict'    => 'commercial',
        'is_safe'    => true,
        'confidence' => 0.99,
        'category'   => 'services',
        'reason'     => 'Коммерческая услуга',
    ]));

    processFreeAdSubmission(103, '100500', $db3, $client3, null, 'msg_user_3');

    $wAssert(!$db3->isInQueue(103), "Коммерческое объявление #103 НЕ добавлено в авто-очередь");
    $adminMsgs3 = array_values(array_filter($client3->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs3[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#103)'), "Коммерческое объявление ушло на ручную модерацию");

    // Сценарий 4: verdict='error' -> ручная модерация
    echo "\n--- 5. Сценарий 4: AI_AUTO_QUEUE_FREE=true, ошибка ИИ (error) ---\n";
    $db4 = new AutoQueueMockDb();
    $db4->ads[104] = $makeAd(104);
    $client4 = new AutoQueueMockMaxClient();

    OpenRouterClient::setGlobalMockExecutor(function (): array {
        return ['', 28, 'Operation timed out', 0];
    });

    processFreeAdSubmission(104, '100500', $db4, $client4, null, 'msg_user_4');

    $wAssert(!$db4->isInQueue(104), "Объявление #104 при ошибке ИИ НЕ добавлено в очередь");
    $wAssert(($db4->savedVerdicts[0]['verdict'] ?? '') === 'error', "В БД сохранен вердикт error");
    $adminMsgs4 = array_values(array_filter($client4->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs4[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#104)'), "При ошибке ИИ объявление ушло на ручную модерацию");
} else {
    // Сценарий 5: AI_AUTO_QUEUE_FREE = false -> прежнее поведение
    echo "\n--- 6. Сценарий 5: AI_AUTO_QUEUE_FREE=false (обратная совместимость) ---\n";
    $db5 = new AutoQueueMockDb();
    $db5->ads[105] = $makeAd(105);
    $client5 = new AutoQueueMockMaxClient();

    $aiCalled = false;
    OpenRouterClient::setGlobalMockExecutor(function () use (&$aiCalled): array {
        $aiCalled = true;
        return ['', 0, '', 200];
    });

    processFreeAdSubmission(105, '100500', $db5, $client5, null, 'msg_user_5');

    $wAssert(!$aiCalled, "При выключенных флагах ИИ-анализ не вызывается");
    $wAssert(!$db5->isInQueue(105), "Объявление #105 НЕ добавлено в очередь");
    $wAssert(str_contains($client5->editedMessages[0]['text'] ?? '', 'отправлено на модерацию'), "Пользователь получил стандартное уведомление о модерации");
    $adminMsgs5 = array_values(array_filter($client5->sentMessages, fn($m) => $m['chat_id'] === '999000'));
    $wAssert(str_contains($adminMsgs5[0]['text'] ?? '', 'НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#105)'), "Админу отправлена стандартная карточка модерации");
}

OpenRouterClient::setGlobalMockExecutor(null);
echo "  Итог воркера ({$workerMode}): {$wPassed}/{$wTotal}\n";
exit(empty($wErrors) ? 0 : 1);
