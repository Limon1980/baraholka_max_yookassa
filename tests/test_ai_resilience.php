<?php
/**
 * tests/test_ai_resilience.php — Комплексное тестирование отказоустойчивости ИИ:
 * 1. Автоматический Retry при HTTP 429 (Rate Limit) и сетевых таймаутах cURL.
 * 2. Исчерпание попыток с логированием.
 * 3. Персистентность статуса 'error' в БД и форматирование карточки админа.
 * 4. Наличие/отсутствие кнопки «🔄 Повторить проверку ИИ» (cmd_ai_retry_{adId}).
 * 5. Обработка callback cmd_ai_retry_{adId} администратором и перерисовка карточки.
 * 6. Сохранение жесткой модерации мата в ЛС бота до создания объявления.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../classes/AiModerator.php';
require_once __DIR__ . '/../classes/CommentModerator.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../bot_handler.php';

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertResilienceCheck(string $title, bool $condition, ?string $detail = null): void {
    global $totalChecks, $passedChecks, $errors;
    $totalChecks++;
    if ($condition) {
        $passedChecks++;
        echo "  ✅ PASS: {$title}\n";
    } else {
        $msg = "FAIL: {$title}" . ($detail ? " | Детали: {$detail}" : "");
        $errors[] = $msg;
        echo "  ❌ {$msg}\n";
    }
}

echo "====================================================================\n";
echo "  ТЕСТИРОВАНИЕ ОТКАЗОУСТОЙЧИВОСТИ ИИ (RETRY, ERROR HANDLING & PM MAT)\n";
echo "====================================================================\n\n";

// =============================================================================
// Тест 1: Автоматический Retry при HTTP 429 (Rate Limit) -> Успех со 2-й попытки
// =============================================================================
echo "--- 1. Тестирование автоматического Retry при HTTP 429 ---\n";

$client1 = new OpenRouterClient('test_key', 'google/gemini-2.5-flash-lite', null, 7, 20, 2, 0);

$attemptsExecuted1 = 0;
$client1->setMockExecutor(function() use (&$attemptsExecuted1) {
    $attemptsExecuted1++;
    if ($attemptsExecuted1 === 1) {
        // 1-я попытка: OpenRouter возвращает 429 Rate Limit
        $resp = json_encode([
            'error' => [
                'message' => 'Provider returned error',
                'code'    => 429,
                'metadata' => [
                    'raw' => 'google/gemini-2.5-flash-lite is temporarily rate-limited upstream. Please retry shortly',
                ],
            ],
        ]);
        return [$resp, 0, '', 429];
    }

    // 2-я попытка: Успех
    $resp = json_encode([
        'choices' => [
            [
                'message' => [
                    'content' => json_encode([
                        'verdict'    => 'free',
                        'is_safe'    => true,
                        'confidence' => 0.98,
                        'category'   => 'used_goods',
                        'reason'     => 'Продажа б/у гитары Yamaha',
                    ]),
                ],
            ],
        ],
    ]);
    return [$resp, 0, '', 200];
});

$result1 = $client1->chatCompletion([['role' => 'user', 'content' => 'Продам гитару Yamaha б/у']]);

assertResilienceCheck("Запрос завершился успешно после retry", $result1['success'] === true);
assertResilienceCheck("Выполнено ровно 2 попытки", $attemptsExecuted1 === 2, "Попыток: {$attemptsExecuted1}");
assertResilienceCheck("Ответ содержит валидный контент", !empty($result1['content']) && str_contains($result1['content'], 'used_goods'));

// Проверка логов ai_errors.log на наличие записи [OpenRouter Retry]
$logFile = (defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/') . 'ai_errors.log';
$logContent = file_exists($logFile) ? file_get_contents($logFile) : '';
assertResilienceCheck(
    "Лог ai_errors.log содержит запись [OpenRouter Retry]",
    str_contains($logContent, '[OpenRouter Retry]') && str_contains($logContent, 'HTTP 429')
);

// =============================================================================
// Тест 2: Retry при сетевом таймауте cURL (errno 28)
// =============================================================================
echo "\n--- 2. Тестирование Retry при сетевом сбое cURL (errno 28 Timeout) ---\n";

$client2 = new OpenRouterClient('test_key', 'google/gemini-2.5-flash-lite', null, 7, 20, 2, 0);
$attemptsExecuted2 = 0;
$client2->setMockExecutor(function() use (&$attemptsExecuted2) {
    $attemptsExecuted2++;
    if ($attemptsExecuted2 === 1) {
        return ['', 28, 'Operation timed out after 20000 milliseconds', 0];
    }
    $resp = json_encode([
        'choices' => [
            [
                'message' => [
                    'content' => json_encode([
                        'verdict'    => 'commercial',
                        'is_safe'    => true,
                        'confidence' => 0.95,
                        'category'   => 'services',
                        'reason'     => 'Ремонт стиральных машин',
                    ]),
                ],
            ],
        ],
    ]);
    return [$resp, 0, '', 200];
});

$result2 = $client2->chatCompletion([['role' => 'user', 'content' => 'Ремонт бытовой техники с выездом']]);
assertResilienceCheck("Запрос после таймаута cURL успешно восстановился", $result2['success'] === true);
assertResilienceCheck("Выполнено ровно 2 попытки", $attemptsExecuted2 === 2);
assertResilienceCheck("Получен корректный вердикт", str_contains($result2['content'] ?? '', 'commercial'));

// =============================================================================
// Тест 3: Исчерпание попыток (All retries failed)
// =============================================================================
echo "\n--- 3. Тестирование полного исчерпания попыток (All attempts failed 429) ---\n";

$client3 = new OpenRouterClient('test_key', 'google/gemini-2.5-flash-lite', null, 7, 20, 2, 0);
$attemptsExecuted3 = 0;
$client3->setMockExecutor(function() use (&$attemptsExecuted3) {
    $attemptsExecuted3++;
    $resp = json_encode([
        'error' => [
            'message' => 'Rate limit exceeded on provider',
            'code'    => 429,
        ],
    ]);
    return [$resp, 0, '', 429];
});

$aiModerator3 = new AiModerator($client3);
$analysis3 = $aiModerator3->analyzeAdText('Продам гитару');

assertResilienceCheck("Итог анализа при исчерпании попыток — success === false", $analysis3['success'] === false);
assertResilienceCheck("Вердикт установлен в 'error'", $analysis3['verdict'] === 'error');
assertResilienceCheck("Уверенность установлена в 0.0", (float)$analysis3['confidence'] === 0.0);
assertResilienceCheck("Пояснение содержит текст ошибки OpenRouter", str_contains($analysis3['reason'], 'Rate limit exceeded'));
assertResilienceCheck("Было совершено ровно 2 попытки", $attemptsExecuted3 === 2);

// =============================================================================
// Тест 4: Персистентность ошибки в БД и форматирование карточки
// =============================================================================
echo "\n--- 4. Тестирование персистентности статуса 'error' и форматирования карточки ---\n";

$adWithError = [
    'id'            => 133,
    'chat_id'       => '333444555',
    'firstname'     => 'Виктор',
    'lastname'      => 'Цой',
    'username'      => 'guitar_master',
    'phone'         => '+79140001122',
    'text'          => 'Продам классическую гитару б/у в хорошем состоянии.',
    'date'          => '2026-10-22 07:09:12',
    'ai_verdict'    => 'error',
    'ai_comment'    => 'OpenRouter API error: Provider returned error (HTTP 429)',
    'ai_confidence' => 0.0,
];

$cardTextModeration = formatAdminCardPost($adWithError, 1, 'moderation');
assertResilienceCheck(
    "Карточка модерации содержит блок ошибки ИИ с пояснением",
    str_contains($cardTextModeration, '🤖 <b>Вердикт ИИ:</b> ⚠ Ошибка проверки') &&
    str_contains($cardTextModeration, 'HTTP 429')
);

// Проверяем, что при публикации/отклонении блок ошибки не теряется
$cardTextPublished = formatAdminCardPost($adWithError, 1, 'published');
assertResilienceCheck(
    "Карточка опубликованного объявления сохраняет блок ошибки проверки ИИ",
    str_contains($cardTextPublished, '🤖 <b>Вердикт ИИ:</b> ⚠ Ошибка проверки')
);

$cardTextRejected = formatAdminCardPost($adWithError, 1, 'rejected');
assertResilienceCheck(
    "Карточка отклоненного объявления сохраняет блок ошибки проверки ИИ",
    str_contains($cardTextRejected, '🤖 <b>Вердикт ИИ:</b> ⚠ Ошибка проверки')
);

// =============================================================================
// Тест 5: Наличие кнопки «🔄 Повторить проверку ИИ» в getMaxAdminCardKeyboard
// =============================================================================
echo "\n--- 5. Тестирование интерактивной кнопки 'cmd_ai_retry_{adId}' в клавиатуре ---\n";

$kbWithError = getMaxAdminCardKeyboard(133, '333444555', true);
$hasRetryBtn = false;
$retryPayload = null;
$retryLabel = null;

foreach ($kbWithError as $row) {
    foreach ($row as $btn) {
        if (($btn['payload'] ?? '') === 'cmd_ai_retry_133') {
            $hasRetryBtn = true;
            $retryPayload = $btn['payload'];
            $retryLabel = $btn['text'];
        }
    }
}

assertResilienceCheck("Кнопка повтора присутствует при hasAiError = true", $hasRetryBtn === true);
assertResilienceCheck("Payload кнопки равен 'cmd_ai_retry_133'", $retryPayload === 'cmd_ai_retry_133');
assertResilienceCheck("Надпись на кнопке: '🔄 Повторить проверку ИИ'", $retryLabel === '🔄 Повторить проверку ИИ');

// При отсутствии ошибки кнопка повтора должна отсутствовать
$kbWithoutError = getMaxAdminCardKeyboard(133, '333444555', false);
$hasRetryBtnFalse = false;
foreach ($kbWithoutError as $row) {
    foreach ($row as $btn) {
        if (($btn['payload'] ?? '') === 'cmd_ai_retry_133') {
            $hasRetryBtnFalse = true;
        }
    }
}
assertResilienceCheck("Кнопка повтора отсутствует при hasAiError = false", $hasRetryBtnFalse === false);

// =============================================================================
// Тест 6: Mock-интеграция вызова cmd_ai_retry_133 через handleMaxUpdate
// =============================================================================
echo "\n--- 6. Тестирование выполнения callback cmd_ai_retry_{adId} администратором ---\n";

class TestResilienceMockApi extends MaxApiClient {
    public array $sentAnswers = [];
    public array $editedMessages = [];
    public array $sentMessages = [];
    public array $deletedMessages = [];

    public function __construct() {
        parent::__construct('mock_token', 'https://mock.max.ru');
    }

    public function sendAnswer(string $callbackId, string $notification = '', array|bool|null $updatedMessage = null): array {
        $this->sentAnswers[] = [
            'callback_id'  => $callbackId,
            'notification' => $notification,
            'text'         => $notification,
        ];
        return ['success' => true];
    }

    public function editMessage(
        string $messageId,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html'
    ): array {
        $this->editedMessages[] = [
            'message_id'  => $messageId,
            'text'        => $text,
            'keyboard'    => $keyboard,
            'attachments' => $attachments,
        ];
        return ['success' => true];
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
        $this->sentMessages[] = [
            'target'   => $target,
            'text'     => $text,
            'keyboard' => $keyboard,
        ];
        return ['success' => true, 'data' => ['message' => ['body' => ['mid' => 'mid_' . uniqid()]]]];
    }

    public function deleteMessage(string $messageId, string|int|null $chatId = null): array {
        $this->deletedMessages[] = $messageId;
        return ['success' => true];
    }
}

class TestResilienceMockDb extends Db {
    public array $savedVerdicts = [];
    public array $adInfoStorage = [];

    public function __construct() {
        $this->adInfoStorage[133] = [
            'id'            => 133,
            'chat_id'       => '333444555',
            'firstname'     => 'Виктор',
            'lastname'      => 'Цой',
            'username'      => 'guitar_master',
            'phone'         => '+79140001122',
            'text'          => 'Продам классическую гитару Yamaha б/у.',
            'date'          => '2026-10-22 07:09:12',
            'ai_verdict'    => 'error',
            'ai_comment'    => 'OpenRouter API error: Provider returned error (HTTP 429)',
            'ai_confidence' => 0.0,
            'moder'         => 0,
            'status'        => 0,
            'pay_status'    => 0,
            'message_id'    => 'mid_admin_card_133',
        ];
    }

    public function getAdInfo(int $adId): ?array {
        return $this->adInfoStorage[$adId] ?? null;
    }

    public function getAdPhotos(int $adId): array {
        return [
            ['photo_id' => 'token_photo_guitar_1'],
        ];
    }

    public function getAdminCardMessageId(int $adId): ?string {
        return 'mid_admin_card_133';
    }

    public function saveAiVerdict(int $adId, string $verdict, ?string $comment = null, ?float $confidence = null): void {
        $this->savedVerdicts[] = [
            'ad_id'      => $adId,
            'verdict'    => $verdict,
            'comment'    => $comment,
            'confidence' => $confidence,
        ];
        if (isset($this->adInfoStorage[$adId])) {
            $this->adInfoStorage[$adId]['ai_verdict'] = $verdict;
            $this->adInfoStorage[$adId]['ai_comment'] = $comment;
            $this->adInfoStorage[$adId]['ai_confidence'] = $confidence;
        }
    }

    public function getUserCommand(string|int $chat_id): string {
        return '';
    }

    public function getDraftId(string|int $chat_id): ?int {
        return null;
    }

    protected function connect(): void {}

    public function isConnected(): bool {
        return true;
    }

    public function query(string $sql, array $params = []): array {
        return [];
    }

    public function execute(string $sql, array $params = []): bool {
        return true;
    }

    public function getUserAdStats(string|int $chatId): array {
        return ['count_3days' => 1, 'count_total' => 1];
    }

    public function registerOrUpdateUser(string|int $chatId, ?string $name = null, ?string $username = null, ?string $phone = null): void {}
}

$mockApi = new TestResilienceMockApi();
$mockDb = new TestResilienceMockDb();

// Замокаем успешный ответ при повторной проверке через глобальный мок
OpenRouterClient::setGlobalMockExecutor(function() {
    $resp = json_encode([
        'choices' => [
            [
                'message' => [
                    'content' => json_encode([
                        'verdict'    => 'free',
                        'is_safe'    => true,
                        'confidence' => 0.98,
                        'category'   => 'used_goods',
                        'reason'     => 'Продажа личной б/у гитары',
                    ]),
                ],
            ],
        ],
    ]);
    return [$resp, 0, '', 200];
});

// Переопределим глобальный клиент через рефлексию или передачу
$mockUpdate = [
    'update_id'   => 999991,
    'update_type' => 'message_callback',
    'callback'    => [
        'callback_id' => 'cb_retry_test_1',
        'payload'     => 'cmd_ai_retry_133',
        'user'        => [
            'user_id'  => (defined('MAX_ADMIN_USER_ID') && MAX_ADMIN_USER_ID != 0 ? (string)MAX_ADMIN_USER_ID : '77712345'),
            'name'     => 'Администратор',
            'username' => 'admin',
        ],
        'message' => [
            'body' => [
                'mid'  => 'mid_admin_card_133',
                'text' => 'Старый текст карточки',
            ],
        ],
    ],
];

handleMaxUpdate($mockUpdate, $mockApi, $mockDb);

assertResilienceCheck(
    "Администратор получил всплывающее уведомление о запуске повторного анализа",
    !empty($mockApi->sentAnswers) && str_contains($mockApi->sentAnswers[0]['text'] ?? '', 'Запущен повторный анализ')
);

assertResilienceCheck(
    "Вердикт ИИ был обновлен и сохранен в БД через saveAiVerdict",
    !empty($mockDb->savedVerdicts) && $mockDb->savedVerdicts[0]['ad_id'] === 133
);

assertResilienceCheck(
    "Сообщение карточки админа было отредактировано (editMessage)",
    count($mockApi->editedMessages) === 1 && $mockApi->editedMessages[0]['message_id'] === 'mid_admin_card_133'
);

$editedCard = $mockApi->editedMessages[0]['text'] ?? '';
assertResilienceCheck(
    "Карточка после повторной проверки содержит вердикт ЧАСТНОЕ (уверенность 98%)",
    str_contains($editedCard, '🟢 ЧАСТНОЕ')
);

$editedKb = $mockApi->editedMessages[0]['keyboard'] ?? [];
$retryStillInKb = false;
foreach ($editedKb as $row) {
    foreach ($row as $btn) {
        if (($btn['payload'] ?? '') === 'cmd_ai_retry_133') {
            $retryStillInKb = true;
        }
    }
}
assertResilienceCheck(
    "Кнопка 'Повторить проверку ИИ' исчезла из отредактированной клавиатуры после успеха",
    $retryStillInKb === false
);

// Сбрасываем глобальный мок
OpenRouterClient::setGlobalMockExecutor(null);

// =============================================================================
// Тест 7: Сохранение жесткой модерации запрещенных слов в ЛС бота до создания объявления
// =============================================================================
echo "\n--- 7. Тестирование сохранения фильтрации стоп-слов в ЛС бота (CommentModerator) ---\n";

$matAdText = "Продам демомат классическую гитару недорого!";
$checkVerdict = CommentModerator::check($matAdText);

assertResilienceCheck(
    "Текст объявления с запрещенным словом перехватывается CommentModerator::check",
    !empty($checkVerdict['is_forbidden']) && $checkVerdict['is_forbidden'] === true
);
assertResilienceCheck(
    "Категория нарушения определена как 'profanity' или 'user_blacklist'",
    in_array($checkVerdict['category'] ?? '', ['profanity', 'user_blacklist'], true)
);

// Проверяем реакцию бота на сообщение со стоп-словом в ЛС через handleMaxUpdate
$mockMatApi = new TestResilienceMockApi();
$mockMatDb = new TestResilienceMockDb();

$mockMatUpdate = [
    'update_id'   => 999992,
    'update_type' => 'message_created',
    'message'     => [
        'sender' => [
            'user_id'  => '998877',
            'name'     => 'Спамер',
            'username' => 'spammer',
        ],
        'recipient' => [
            'chat_id'   => 123456,
            'chat_type' => 'dialog',
        ],
        'body' => [
            'mid'  => 'mid_spam_mat_1',
            'text' => 'Продам грубслово и браньдемо какую-то',
        ],
    ],
];

handleMaxUpdate($mockMatUpdate, $mockMatApi, $mockMatDb);

assertResilienceCheck(
    "Сообщение с запрещенным словом в ЛС было удалено через deleteMessage",
    !empty($mockMatApi->deletedMessages) && in_array('mid_spam_mat_1', $mockMatApi->deletedMessages, true)
);

$warnSent = false;
foreach ($mockMatApi->sentMessages as $msg) {
    if (str_contains($msg['text'] ?? '', 'Сообщение заблокировано') && str_contains($msg['text'] ?? '', 'нецензурной лексики')) {
        $warnSent = true;
    }
}
assertResilienceCheck(
    "Пользователю в ЛС отправлено предупреждение о недопустимости брани",
    $warnSent === true
);

// =============================================================================
// Итоги
// =============================================================================
echo "\n=======================================================\n";
echo "ИТОГО ПРОВЕРОК: {$totalChecks} | УСПЕШНО: {$passedChecks} | ОШИБОК: " . count($errors) . "\n";
echo "=======================================================\n";

if (!empty($errors)) {
    echo "\n❌ Список обнаруженных ошибок:\n";
    foreach ($errors as $e) {
        echo " - {$e}\n";
    }
    exit(1);
}

echo "\n🎉 ВСЕ ТЕСТЫ ОТКАЗОУСТОЙЧИВОСТИ ИИ И ОБРАБОТКИ ОШИБОК ПРОЙДЕНЫ УСПЕШНО!\n";
exit(0);
