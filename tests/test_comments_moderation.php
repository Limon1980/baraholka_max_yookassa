<?php
/**
 * tests/test_comments_moderation.php — Автономный модульный тест автомодерации комментариев MAX
 *
 * Запуск: php tests/test_comments_moderation.php
 */

require_once __DIR__ . '/../classes/CommentModerator.php';

echo "=== [Тестирование сервиса автомодерации CommentModerator] ===\n\n";

$passed = 0;
$failed = 0;

function assertCheck(string $description, bool $condition, ?string $extra = null): void {
    global $passed, $failed;
    if ($condition) {
        echo "  ✅ PASS: {$description}\n";
        $passed++;
    } else {
        echo "  ❌ FAIL: {$description}" . ($extra ? " ({$extra})" : "") . "\n";
        $failed++;
    }
}

// -----------------------------------------------------------------------------
// Тест 1: Базовые стоп-слова из демонстрационного словаря (user_blacklist)
// -----------------------------------------------------------------------------
echo "1. Тестирование прямых стоп-слов владельца:\n";

$ownerWords = [
    'стопслово'   => 'стопслово',
    'демобан'     => 'демобан',
    'спам_запрет' => 'спам_запрет',
    'блоктест'    => 'блоктест',
];

foreach ($ownerWords as $word => $expected) {
    $res = CommentModerator::check($word);
    assertCheck(
        "Слово '{$word}' блокируется в категории user_blacklist",
        $res !== null && $res['is_forbidden'] === true && $res['category'] === CommentModerator::CATEGORY_USER_BLACKLIST,
        json_encode($res, JSON_UNESCAPED_UNICODE)
    );
}

// -----------------------------------------------------------------------------
// Тест 2: Anti-Bypass Normalizer (обходы фильтров)
// -----------------------------------------------------------------------------
echo "\n2. Тестирование обходов фильтров (Anti-Bypass Normalizer):\n";

$bypasses = [
    'с.т.о.п.с.л.о.в.о' => 'Точки между буквами (с.т.о.п.с.л.о.в.о)',
    'c.т.o.п.c.л.o.в.o' => 'Смесь латиницы и кириллицы с точками (c.т.o.п.c.л.o.в.o)',
    'stopslovo'         => 'Транслит латиницей (stopslovo)',
    'ст*пслово'         => 'Звездочка вместо гласной (ст*пслово)',
    'стоооопслово'      => 'Растягивание гласных (стоооопслово)',
    'ддееммооббаанн'    => 'Удвоение согласных и гласных (ддееммооббаанн)',
    'с т о п с л о в о' => 'Пробелы между буквами (с т о п с л о в о)',
    'д.е.м.о.м.а.т'     => 'Точки между всеми буквами (д.е.м.о.м.а.т)',
    'ст0псл0в0'         => 'Цифры-заменители (ст0псл0в0)',
    'demomat'           => 'Транслит demomat',
];

foreach ($bypasses as $text => $label) {
    $res = CommentModerator::check($text);
    assertCheck(
        "Обход '{$label}' успешно распознан и заблокирован",
        $res !== null && $res['is_forbidden'] === true,
        "Текст: '{$text}', результат: " . json_encode($res, JSON_UNESCAPED_UNICODE)
    );
}

// -----------------------------------------------------------------------------
// Тест 3: Защита от ложных срабатываний (Whitelist)
// -----------------------------------------------------------------------------
echo "\n3. Тестирование защиты от ложных срабатываний (Whitelist):\n";

$safePhrases = [
    'Учебный блоктест для проверки документации'      => 'Контекстное исключение: учебный блоктест',
    'Оформление авто страхование без очередей'        => 'Слово страхование',
    'Колебания курса валют на этой неделе'            => 'Слово колебания',
    'Продам свежий хлеб и выпечку'                    => 'Слово хлеб',
    'Потребовалось обновить мебель в комнате'         => 'Слово потребовалось',
    'Продам детскую коляску в отличном состоянии'     => 'Обычное частное объявление',
];

foreach ($safePhrases as $text => $label) {
    $res = CommentModerator::check($text);
    $norm = CommentModerator::normalizeText($text);
    $isWhitelisted = CommentModerator::isWhitelisted($text, $norm);

    assertCheck(
        "Фраза '{$label}' НЕ блокируется",
        $res === null && ($isWhitelisted || !str_contains($label, 'исключение')),
        "Текст: '{$text}', ошибочно заблокировано: " . json_encode($res, JSON_UNESCAPED_UNICODE)
    );
}

// -----------------------------------------------------------------------------
// Тест 4: Проверка всех категорий демонстрационного словаря
// -----------------------------------------------------------------------------
echo "\n4. Тестирование категорий нарушений:\n";

$rfCases = [
    [
        'text'     => 'Реклама запрет_вещество и нарко_демо в городе',
        'category' => CommentModerator::CATEGORY_DRUGS,
        'label'    => 'Категория drugs (нарко_демо)',
    ],
    [
        'text'     => 'Купить фейк_документ без проверок',
        'category' => CommentModerator::CATEGORY_ILLEGAL_GOODS,
        'label'    => 'Категория illegal_goods (фейк_документ)',
    ],
    [
        'text'     => 'Сообщение с маркером экстрем_демо',
        'category' => CommentModerator::CATEGORY_EXTREMISM,
        'label'    => 'Категория extremism (экстрем_демо)',
    ],
    [
        'text'     => 'Скам_обнал быстрый перевод на карту',
        'category' => CommentModerator::CATEGORY_SCAM,
        'label'    => 'Категория scam (скам_обнал)',
    ],
    [
        'text'     => 'Осторожно мошенник_демо и фишинг',
        'category' => CommentModerator::CATEGORY_SCAM,
        'label'    => 'Категория scam (мошенник_демо)',
    ],
    [
        'text'     => 'Этот дурацкий диван демомат забирайте',
        'category' => CommentModerator::CATEGORY_PROFANITY,
        'label'    => 'Категория profanity (демомат)',
    ],
    [
        'text'     => 'Недопустимое грубслово в чате',
        'category' => CommentModerator::CATEGORY_PROFANITY,
        'label'    => 'Категория profanity (грубслово)',
    ],
    [
        'text'     => 'Сообщение содержит браньдемо',
        'category' => CommentModerator::CATEGORY_PROFANITY,
        'label'    => 'Категория profanity (браньдемо)',
    ],
];

foreach ($rfCases as $case) {
    $res = CommentModerator::check($case['text']);
    assertCheck(
        "Кейс '{$case['label']}' -> категория {$case['category']}",
        $res !== null && $res['is_forbidden'] === true && $res['category'] === $case['category'],
        "Текст: '{$case['text']}', получен результат: " . json_encode($res, JSON_UNESCAPED_UNICODE)
    );
}

// -----------------------------------------------------------------------------
// Тест 5: Проверка структуры ответа CommentModerator::check()
// -----------------------------------------------------------------------------
echo "\n5. Тестирование структуры ответа вердикта:\n";

$testVerdict = CommentModerator::check("Продам нарко_демо в городе");
$hasFields = isset(
    $testVerdict['is_forbidden'],
    $testVerdict['category'],
    $testVerdict['category_title'],
    $testVerdict['matched_word'],
    $testVerdict['matched_pattern']
);

assertCheck(
    "Структура ответа вердикта содержит все требуемые поля",
    $hasFields && $testVerdict['is_forbidden'] === true,
    json_encode($testVerdict, JSON_UNESCAPED_UNICODE)
);

// -----------------------------------------------------------------------------
// Тест 6: Проверка клавиатуры карточки уведомления администратора
// -----------------------------------------------------------------------------
echo "\n6. Тестирование клавиатуры карточки автомодерации (getMaxCommentModerationKeyboard):\n";

require_once __DIR__ . '/../keyboard.php';

$testChatId = '-2167080297853890285825454261361430446';
$testNick = 'offender_max';
$testUserId = '555777888';

$modKb = getMaxCommentModerationKeyboard($testChatId, $testNick, $testUserId);

assertCheck(
    "Клавиатура содержит 2 ряда кнопок",
    count($modKb) === 2,
    "Количество рядов: " . count($modKb)
);

$row0 = $modKb[0][0] ?? [];
assertCheck(
    "Первая кнопка — ссылка на канал: https://max.ru/{channelName}",
    ($row0['type'] ?? '') === 'link' && str_contains($row0['url'] ?? '', 'https://max.ru/'),
    json_encode($row0, JSON_UNESCAPED_UNICODE)
);

$row1_btn0 = $modKb[1][0] ?? [];
assertCheck(
    "Вторая кнопка — ссылка на профиль автора: https://max.ru/{username}",
    ($row1_btn0['type'] ?? '') === 'link' && ($row1_btn0['url'] ?? '') === "https://max.ru/{$testNick}",
    json_encode($row1_btn0, JSON_UNESCAPED_UNICODE)
);

$row1_btn1 = $modKb[1][1] ?? [];
assertCheck(
    "Третья кнопка — вызов инкогнито-диалога с нарушителем (cmd_reply_user_{userId})",
    ($row1_btn1['type'] ?? '') === 'callback' && ($row1_btn1['payload'] ?? '') === "cmd_reply_user_{$testUserId}",
    json_encode($row1_btn1, JSON_UNESCAPED_UNICODE)
);

// -----------------------------------------------------------------------------
// Тест 7: Mock-интеграция handleGroupCommentModeration и handleMaxUpdate
// -----------------------------------------------------------------------------
echo "\n7. Тестирование полного пайплайна перехвата и модерации (Mock API & DB):\n";

require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../bot_handler.php';

class TestMockApiClient extends MaxApiClient {
    public array $deletedMessages = [];
    public array $sentMessages = [];

    public function __construct() {
        parent::__construct('mock_token', 'https://mock.max.ru');
    }

    public function getMessage(string $messageId): array {
        return ['ok' => true, 'data' => []];
    }

    public function getComment(string $postId, string $commentId): array {
        return ['ok' => true, 'data' => []];
    }

    public function deleteMessage(string $messageId, string|int|null $chatId = null): array {
        $this->deletedMessages[] = $messageId;
        return ['ok' => true];
    }

    public function deleteComment(string $postId, string $commentId): array {
        $this->deletedMessages[] = $commentId;
        return ['ok' => true, 'data' => ['success' => true]];
    }

    public function sendMessage(string|int $target, string $text, array $keyboard = [], array $attachments = [], string $format = 'html', bool $notify = true, bool $isChat = false): array {
        $this->sentMessages[] = [
            'chat_id'  => (string)$target,
            'text'     => $text,
            'keyboard' => $keyboard,
        ];
        return ['ok' => true];
    }

    public function sendToChat(string|int $chatId, string $text, array $keyboard = [], array $attachments = [], string $format = 'html', bool $notify = true): array {
        return $this->sendMessage($chatId, $text, $keyboard, $attachments, $format, $notify, true);
    }
}

class TestMockDb extends Db {
    public array $loggedComments = [];
    public array $registeredUsers = [];

    public function __construct() {}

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

    public function clearUserCommand(string|int $chat_id): void {}

    public function getUserAdStats(string|int $chatId): array {
        return ['count_3days' => 1, 'count_total' => 1];
    }

    public function getAdByChannelMessageId(string $messageId): ?array {
        if ($messageId === 'mid.ffffb77cea5bcfae01a15c0df71d29e4') {
            return [
                'id'    => 105,
                'text'  => 'Продам куртку зимнюю новую размер 48',
                'price' => 2500,
            ];
        }
        return null;
    }

    public function logDeletedComment(
        string $chatId,
        string $messageId,
        string $userId,
        ?string $userName,
        ?string $username,
        string $messageText,
        string $matchedWord,
        string $category = 'blacklist'
    ): bool {
        $this->loggedComments[] = [
            'chat_id'      => $chatId,
            'message_id'   => $messageId,
            'user_id'      => $userId,
            'user_name'    => $userName,
            'username'     => $username,
            'message_text' => $messageText,
            'matched_word' => $matchedWord,
            'category'     => $category,
        ];
        return true;
    }

    public function registerOrUpdateUser(string|int $chat_id, ?string $name = null, ?string $username = null, ?string $phone = null): void {
        $this->registeredUsers[(string)$chat_id] = ['name' => $name, 'username' => $username];
    }

    public function getUserCommand(string|int $chat_id): string { return ''; }
    public function getDraftId(string|int $chat_id): ?int { return null; }
    public function countTodayAds(string|int $chat_id): int { return 0; }
    public function getUserAds(string|int $chat_id, int $limit = 5): array { return []; }
}

$mockClient = new TestMockApiClient();
$mockDb = new TestMockDb();
$testAdminId = '999111';

// 7.1. Чистый комментарий из ветки обсуждений
$cleanCommentUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => ['chat_id' => $testChatId, 'chat_type' => 'chat'],
        'sender'    => ['user_id' => '1001', 'name' => 'Иван Иванов', 'username' => 'ivan_good'],
        'body'      => ['mid' => 'mid_clean_101', 'text' => 'Продам детскую коляску за 3000 руб'],
    ],
];

handleGroupCommentModeration($cleanCommentUpdate, $mockClient, $mockDb, $testAdminId);

assertCheck(
    "Чистый комментарий не удаляется",
    empty($mockClient->deletedMessages),
    "Удалено сообщений: " . count($mockClient->deletedMessages)
);
assertCheck(
    "Чистый комментарий не логируется в БД",
    empty($mockDb->loggedComments),
    "Записей в БД: " . count($mockDb->loggedComments)
);
assertCheck(
    "По чистому комментарию админ не уведомляется",
    empty($mockClient->sentMessages),
    "Отправлено админу: " . count($mockClient->sentMessages)
);

// 7.2. Запрещенный комментарий (drugs)
$badCommentUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => ['chat_id' => $testChatId, 'chat_type' => 'chat'],
        'sender'    => ['user_id' => '1002', 'name' => 'Спамер Спамеров', 'username' => 'spammer_bot'],
        'body'      => ['mid' => 'mid_bad_201', 'text' => 'Реклама нарко_демо в городе дешево'],
    ],
];

handleGroupCommentModeration($badCommentUpdate, $mockClient, $mockDb, $testAdminId);

assertCheck(
    "Запрещенный комментарий немедленно удаляется через deleteMessage(mid)",
    in_array('mid_bad_201', $mockClient->deletedMessages, true),
    "Удаленные mid: " . json_encode($mockClient->deletedMessages)
);
assertCheck(
    "Удаление фиксируется в БД через logDeletedComment",
    count($mockDb->loggedComments) === 1 && $mockDb->loggedComments[0]['category'] === 'drugs',
    "Записи в БД: " . json_encode($mockDb->loggedComments, JSON_UNESCAPED_UNICODE)
);
assertCheck(
    "Администратору отправляется карточка уведомления",
    count($mockClient->sentMessages) === 1 && str_contains($mockClient->sentMessages[0]['text'], 'комментарий в канале'),
    "Отправлено сообщений: " . count($mockClient->sentMessages)
);

// 7.3. Сообщение администратора в комментариях со стоп-словом (НЕ должно удаляться)
$adminCommentUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => ['chat_id' => $testChatId, 'chat_type' => 'chat'],
        'sender'    => ['user_id' => $testAdminId, 'name' => 'Администратор', 'username' => 'admin_max'],
        'body'      => ['mid' => 'mid_admin_301', 'text' => 'Предупреждение: стопслово и демомат запрещены правилами!'],
    ],
];

$preDeletedCount = count($mockClient->deletedMessages);
handleGroupCommentModeration($adminCommentUpdate, $mockClient, $mockDb, $testAdminId, true);

assertCheck(
    "Сообщение администратора в комментариях НЕ удаляется при включенном exemptAdmin",
    count($mockClient->deletedMessages) === $preDeletedCount,
    "Удалено сообщений админа: " . (count($mockClient->deletedMessages) - $preDeletedCount)
);

// 7.3b. Сообщение администратора со стоп-словом при выключенном exemptAdmin (режим тестирования)
$preDeletedCount = count($mockClient->deletedMessages);
handleGroupCommentModeration($adminCommentUpdate, $mockClient, $mockDb, $testAdminId, false);

assertCheck(
    "Сообщение администратора в комментариях удаляется при выключенном exemptAdmin (режим тестирования)",
    count($mockClient->deletedMessages) === $preDeletedCount + 1,
    "Удалено сообщений админа: " . (count($mockClient->deletedMessages) - $preDeletedCount)
);

// 7.4. Сквозная проверка через handleMaxUpdate (сообщения из ветки комментариев)
$throughUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => ['chat_id' => $testChatId, 'chat_type' => 'chat'],
        'sender'    => ['user_id' => '1003', 'name' => 'Нарушитель', 'username' => 'violator'],
        'body'      => ['mid' => 'mid_bad_302', 'text' => 'с.т.о.п.с.л.о.в.о вам, а не покупка'],
    ],
];

handleMaxUpdate($throughUpdate, $mockClient, $mockDb);

assertCheck(
    "Сквозной перехват через handleMaxUpdate удаляет комментарий с замаскированным стоп-словом",
    in_array('mid_bad_302', $mockClient->deletedMessages, true),
    "Удаленные mid: " . json_encode($mockClient->deletedMessages)
);

// 7.5. Личное сообщение /start от пользователя
$mockClient->sentMessages = [];
$userStartUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => [
            'chat_type' => 'dialog',
            'chat_id'   => 393858597,
            'user_id'   => 388110501,
        ],
        'sender' => [
            'user_id'    => 100000001,
            'first_name' => 'User Test',
            'last_name'  => '',
            'name'       => 'User Test',
            'is_bot'     => false,
        ],
        'body' => [
            'mid'  => 'mid.000000001779ce2501a161fdf3b56a52',
            'text' => '/start',
        ],
    ],
];

handleMaxUpdate($userStartUpdate, $mockClient, $mockDb);

$userGotWelcome = false;
foreach ($mockClient->sentMessages as $msg) {
    if ($msg['chat_id'] === '100000001' && str_contains($msg['text'], 'Барахолк')) {
        $userGotWelcome = true;
        break;
    }
}

assertCheck(
    "Личное сообщение /start (chat_type: dialog) НЕ перехватывается автомодерацией и отвечает приветствием",
    $userGotWelcome,
    "Отправлено сообщений: " . json_encode($mockClient->sentMessages, JSON_UNESCAPED_UNICODE)
);

// 7.6. Событие comment_created из вебхука канала
$mockClient->deletedMessages = [];
$mockClient->sentMessages = [];
$mockDb->loggedComments = [];

$realCommentUpdate = [
    'update_type' => 'comment_created',
    'message' => [
        'recipient' => [
            'chat_type' => 'channel',
            'chat_id'   => -10000000000001,
            'post_id'   => 'mid.ffffb77cea5bcfae01a15c7bd6b825bb',
        ],
        'timestamp' => 1792645855817,
        'body' => [
            'mid'  => 'mid.ffffb77cea5bcfae01a16204fa493acd',
            'seq'  => 117482838806837965,
            'text' => 'стопслово',
        ],
        'url' => 'https://max.ru/your_channel_name/AaFiBPpJOs0',
    ],
    'timestamp' => 1792645855817,
];

handleMaxUpdate($realCommentUpdate, $mockClient, $mockDb);

assertCheck(
    "Событие comment_created со словом 'стопслово' перехватывается и удаляется",
    in_array('mid.ffffb77cea5bcfae01a16204fa493acd', $mockClient->deletedMessages, true),
    "Удаленные mid: " . json_encode($mockClient->deletedMessages)
);

assertCheck(
    "Событие comment_created фиксируется в БД",
    count($mockDb->loggedComments) === 1 && $mockDb->loggedComments[0]['matched_word'] === 'стопслово',
    "Записи в БД: " . json_encode($mockDb->loggedComments, JSON_UNESCAPED_UNICODE)
);

// 7.7. Личное сообщение в боте с запрещенной лексикой («демомат»)
$mockClient->deletedMessages = [];
$mockClient->sentMessages = [];

$pmBadUpdate = [
    'update_type' => 'message_created',
    'message' => [
        'recipient' => [
            'chat_type' => 'dialog',
            'chat_id'   => 393858597,
        ],
        'sender' => [
            'user_id' => 100000001,
            'name'    => 'User Test',
        ],
        'body' => [
            'mid'  => 'mid.pm_bad_test_01',
            'text' => 'демомат',
        ],
    ],
];

handleMaxUpdate($pmBadUpdate, $mockClient, $mockDb);

assertCheck(
    "Запрещенное сообщение в боте ('демомат') удаляется через deleteMessage",
    in_array('mid.pm_bad_test_01', $mockClient->deletedMessages, true),
    "Удаленные mid: " . json_encode($mockClient->deletedMessages)
);

$warnSent = false;
foreach ($mockClient->sentMessages as $msg) {
    if (str_contains($msg['text'], 'заблокировано') || str_contains($msg['text'], 'запрещенных')) {
        $warnSent = true;
        break;
    }
}

assertCheck(
    "Пользователю в боте отправляется предупреждение о запрете недопустимой лексики",
    $warnSent,
    "Отправлено сообщений: " . json_encode($mockClient->sentMessages, JSON_UNESCAPED_UNICODE)
);

// -----------------------------------------------------------------------------
// Итоги
// -----------------------------------------------------------------------------
echo "\n=======================================================\n";
echo "ИТОГО ТЕСТОВ: " . ($passed + $failed) . " | УСПЕШНО: {$passed} | ОШИБОК: {$failed}\n";
echo "=======================================================\n";

if ($failed > 0) {
    exit(1);
}
