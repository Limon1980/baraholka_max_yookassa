<?php
/**
 * test_prevent_duplicate_submission.php
 * Интеграционный тест защиты от повторной отправки объявления на модерацию
 * и блокировки действий с черновиком (Задача 11).
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../bot_handler.php';

echo "=== Запуск тестов защиты от повторной отправки (Task 11) ===\n\n";

/**
 * Mock Db без подключения к MySQL
 */
class MockDb extends Db {
    public array $ads = [];
    public array $userCommands = [];
    public array $deletedAds = [];
    public array $photos = [];
    public array $moderationHistory = [];

    public function __construct() {
        // Не подключаемся к MySQL в тестовой среде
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

    public function isPinSlotAvailable(): bool {
        return false;
    }

    public function getAdInfo(int $id): ?array {
        return $this->ads[$id] ?? null;
    }

    public function setAdModeration(int $id, int $moder, int $post = 0, ?string $publishedAt = null): bool {
        if (!isset($this->ads[$id])) {
            return false;
        }
        $this->ads[$id]['moder'] = $moder;
        $this->ads[$id]['post'] = $post;
        $this->moderationHistory[] = ['id' => $id, 'moder' => $moder, 'post' => $post];
        return true;
    }

    public function deleteAd(int $id): void {
        $this->deletedAds[] = $id;
        unset($this->ads[$id]);
    }

    public function clearUserCommand(string|int $chat_id): void {
        unset($this->userCommands[(string)$chat_id]);
    }

    public function setCommand(string|int $chat_id, string $comand): void {
        $this->userCommands[(string)$chat_id] = $comand;
    }

    public function getAdPhotos(int $ad_id): array {
        return $this->photos[$ad_id] ?? [];
    }

    public function registerOrUpdateUser(
        string|int $chatId,
        ?string $name = null,
        ?string $username = null,
        ?string $phone = null
    ): void {}
    public function saveAdminCardMessageId(int $postId, string $messageId): bool {
        return true;
    }
    public function saveAiVerdict(int $adId, string $verdict, ?string $comment = null, ?float $confidence = null): void {}
}

/**
 * Mock MaxApiClient без сетевых запросов
 */
class MockMaxApiClient extends MaxApiClient {
    public array $sentMessages = [];
    public array $editedMessages = [];
    public array $answers = [];
    public array $deletedMessages = [];

    public function __construct() {
        // Без сетевых запросов
    }

    public function deleteMessage(string $messageId, string|int|null $chatId = null): array {
        $this->deletedMessages[] = $messageId;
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
        $this->sentMessages[] = [
            'chat_id'     => (string)$target,
            'text'        => $text,
            'keyboard'    => $keyboard,
            'attachments' => $attachments,
        ];
        return [
            'ok'   => true,
            'data' => [
                'message' => [
                    'body' => [
                        'mid' => 'mid_' . uniqid(),
                    ],
                ],
            ],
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
            'message_id'  => $messageId,
            'text'        => $text,
            'keyboard'    => $keyboard,
            'attachments' => $attachments,
            'format'      => $format,
        ];
        return ['ok' => true];
    }

    public function sendAnswer(string $callbackId, string $notification = '', array|bool|null $updatedMessage = null): array {
        $this->answers[] = [
            'callback_id'    => $callbackId,
            'notification'   => $notification,
            'updatedMessage' => $updatedMessage,
        ];
        return ['ok' => true];
    }
}

$db = new MockDb();
$client = new MockMaxApiClient();

$userId = 12345;
$authorChatId = (string)$userId;

// Подготовка объявления-черновика
$adId = 101;
$db->ads[$adId] = [
    'id'         => $adId,
    'chat_id'    => $authorChatId,
    'text'       => "Продам велосипед в идеальном состоянии. 89991234567",
    'phone'      => "89991234567",
    'username'   => "cyclist",
    'moder'      => 0,
    'post'       => 0,
    'date'       => date('Y-m-d H:i:s'),
    'pay_status' => 0,
];
$db->photos[$adId] = [
    ['id' => 1, 'ad_id' => $adId, 'photo_id' => 'token_photo_1'],
];

// Helper создания payload update
function makeCallbackUpdate(string $payload, int|string $userId, string $msgId = 'msg_draft_101', string $cbId = 'cb_1'): array {
    return [
        'update_type' => 'message_callback',
        'callback_id' => $cbId,
        'payload'     => $payload,
        'user'        => [
            'user_id'    => $userId,
            'name'       => 'Test User',
            'username'   => 'testuser',
        ],
        'callback'    => [
            'callback_id' => $cbId,
            'payload'     => $payload,
            'user_id'     => $userId,
            'message'     => [
                'body' => [
                    'mid' => $msgId,
                ],
            ],
        ],
    ];
}

// -----------------------------------------------------------------------------
// Тест 1: Первичное нажатие «Опубликовать» (publish_{id}) с msgId (Single Notice UX)
// -----------------------------------------------------------------------------
echo "[Тест 1] Первичное нажатие publish_{$adId} (проверка Single Notice UX)...\n";
$update1 = makeCallbackUpdate("publish_{$adId}", $userId, 'msg_draft_101', 'cb_101_1');
handleMaxUpdate($update1, $client, $db);

assert($db->ads[$adId]['moder'] === 1, "Черновик должен перейти в moder = 1");
assert($db->ads[$adId]['post'] === 0, "Черновик должен иметь post = 0");

// Проверяем, что для пользователя вызван ровно ОДИН editMessage и НЕТ отдельного sendMessage
assert(count($client->editedMessages) === 1, "Должен быть ровно один вызов editMessage для пользователя");
$lastEdit = end($client->editedMessages);
assert($lastEdit['message_id'] === 'msg_draft_101', "editMessage вызван для правильного mid");
assert(str_contains($lastEdit['text'], "✅ <b>Объявление #101 отправлено на модерацию!</b>"), "Текст editMessage должен содержать номер #101");
assert(str_contains($lastEdit['text'], "Администратор проверит ваше объявление"), "Текст должен содержать пояснение о модерации");
assert(!str_contains($lastEdit['text'], "Кнопки управления черновиком более недоступны"), "Промежуточное дублирующее сообщение должно отсутствовать");
assert($lastEdit['keyboard'] === getMaxStartKeyboard(), "Кнопки черновика должны быть заменены на кнопки главного меню");

// Проверяем, что пользователю НЕ отправлялось дополнительное sendMessage
$userSentMessages = array_filter($client->sentMessages, fn($m) => $m['chat_id'] === (string)$userId);
assert(empty($userSentMessages), "Пользователю не должно отправляться отдельное sendMessage при наличии msgId");

$lastAnswer = end($client->answers);
assert(!empty($lastAnswer), "sendAnswer должен быть вызван");
assert(str_contains($lastAnswer['notification'], "отправлено на модерацию"), "Toast должен информировать об отправке");

echo "  -> OK: moder=1, post=0, ровно одно редактирование с номером #101 и кнопками главного меню, без дублирования sendMessage.\n\n";

// -----------------------------------------------------------------------------
// Тест 1b: Первичное нажатие «Опубликовать» при отсутствии msgId (Fallback на sendMessage)
// -----------------------------------------------------------------------------
echo "[Тест 1b] Публикация без msgId (fallback на sendMessage)...\n";
$adIdFallback = 104;
$db->ads[$adIdFallback] = [
    'id'         => $adIdFallback,
    'chat_id'    => $authorChatId,
    'text'       => "Объявление без message_id 89991234567",
    'phone'      => "89991234567",
    'username'   => "testuser",
    'moder'      => 0,
    'post'       => 0,
    'date'       => date('Y-m-d H:i:s'),
    'pay_status' => 0,
];
$db->photos[$adIdFallback] = [
    ['id' => 2, 'ad_id' => $adIdFallback, 'photo_id' => 'token_photo_2'],
];

$client->sentMessages = [];
$client->editedMessages = [];
$client->answers = [];

// Создаем update без mid
$updateFallback = makeCallbackUpdate("publish_{$adIdFallback}", $userId, '', 'cb_104_1');
unset($updateFallback['callback']['message']); // Убираем блок message полностью

handleMaxUpdate($updateFallback, $client, $db);

assert($db->ads[$adIdFallback]['moder'] === 1, "Черновик 104 должен перейти в moder = 1");
assert(empty($client->editedMessages), "При отсутствии msgId editMessage вызываться не должен");

$userFallbackSent = array_filter($client->sentMessages, fn($m) => $m['chat_id'] === (string)$userId);
assert(count($userFallbackSent) === 1, "При отсутствии msgId пользователю должно отправиться ровно одно sendMessage");
$firstUserSent = reset($userFallbackSent);
assert(str_contains($firstUserSent['text'], "✅ <b>Объявление #104 отправлено на модерацию!</b>"), "Текст sendMessage должен содержать номер #104");
assert($firstUserSent['keyboard'] === getMaxStartKeyboard(), "sendMessage должен содержать главное меню");

echo "  -> OK: При отсутствии msgId корректно сработал fallback на sendMessage с главным меню.\n\n";

// -----------------------------------------------------------------------------
// Тест 2: Повторное нажатие «Опубликовать» (publish_{id}) на том же объявлении
// -----------------------------------------------------------------------------
echo "[Тест 2] Повторное нажатие publish_{$adId} (защита от дублей)...\n";
$client->sentMessages = [];
$client->editedMessages = [];
$client->answers = [];
$initialModHistoryCount = count($db->moderationHistory);

$update2 = makeCallbackUpdate("publish_{$adId}", $userId, 'msg_draft_101', 'cb_101_2');
handleMaxUpdate($update2, $client, $db);

assert($db->ads[$adId]['moder'] === 1 && $db->ads[$adId]['post'] === 0, "Статус объявления не должен меняться");
assert(count($db->moderationHistory) === $initialModHistoryCount, "setAdModeration не должен вызываться повторно");
assert(empty($client->sentMessages), "Администратору и в канал НЕ должны отправляться повторные сообщения");

$lastEdit2 = end($client->editedMessages);
assert(!empty($lastEdit2), "editMessage должен быть вызван для повторного клика");
assert(str_contains($lastEdit2['text'], "уже находится на модерации"), "Сообщение должно информировать, что объявление уже на модерации");
assert(empty($lastEdit2['keyboard']), "Клавиатура должна оставаться пустой");

$lastAnswer2 = end($client->answers);
assert(!empty($lastAnswer2), "sendAnswer должен вернуть toast");
assert(str_contains($lastAnswer2['notification'], "уже отправлено на модерацию"), "Toast должен предупреждать о повторном клике");

echo "  -> OK: Повторная отправка заблокирована, карточка админу не продублирована, показан toast.\n\n";

// -----------------------------------------------------------------------------
// Тест 3: Попытка удаления delete_{id} на объявлении, отправленном на модерацию
// -----------------------------------------------------------------------------
echo "[Тест 3] Попытка удаления delete_{$adId} для объявления на модерации...\n";
$client->sentMessages = [];
$client->editedMessages = [];
$client->answers = [];

$update3 = makeCallbackUpdate("delete_{$adId}", $userId, 'msg_draft_101', 'cb_101_3');
handleMaxUpdate($update3, $client, $db);

assert(isset($db->ads[$adId]), "Объявление НЕ должно быть удалено из базы!");
assert(!in_array($adId, $db->deletedAds, true), "deleteAd НЕ должен вызываться!");

$lastAnswer3 = end($client->answers);
assert(!empty($lastAnswer3), "sendAnswer должен вернуть toast");
assert(str_contains($lastAnswer3['notification'], "Нельзя удалить объявление"), "Toast должен сообщать о невозможности удаления");

$lastEdit3 = end($client->editedMessages);
assert(!empty($lastEdit3), "editMessage должен быть вызван");
assert(str_contains($lastEdit3['text'], "Удаление черновика невозможно"), "Текст должен информировать о невозможности удаления");
assert(empty($lastEdit3['keyboard']), "Клавиатура удалена");

echo "  -> OK: Удаление заблокировано, объявление сохранено в БД, показан toast.\n\n";

// -----------------------------------------------------------------------------
// Тест 4: Попытка вызова add_photo_{id} на объявлении, отправленном на модерацию
// -----------------------------------------------------------------------------
echo "[Тест 4] Попытка добавления фото add_photo_{$adId} для объявления на модерации...\n";
$client->sentMessages = [];
$client->editedMessages = [];
$client->answers = [];

$update4 = makeCallbackUpdate("add_photo_{$adId}", $userId, 'msg_draft_101', 'cb_101_4');
handleMaxUpdate($update4, $client, $db);

assert(!isset($db->userCommands[(string)$userId]), "Команда пользователя НЕ должна переключаться на /addphoto!");

$lastAnswer4 = end($client->answers);
assert(!empty($lastAnswer4), "sendAnswer должен вернуть toast");
assert(str_contains($lastAnswer4['notification'], "Добавление фото невозможно"), "Toast должен сообщать о невозможности добавления фото");

$lastEdit4 = end($client->editedMessages);
assert(!empty($lastEdit4), "editMessage должен быть вызван");
assert(str_contains($lastEdit4['text'], "Добавление фото невозможно"), "Текст должен информировать о невозможности добавления фото");

echo "  -> OK: Добавление фото заблокировано, статус /addphoto не установлен.\n\n";

// -----------------------------------------------------------------------------
// Тест 5: Успешное удаление черновика в статусе moder = 0, post = 0
// -----------------------------------------------------------------------------
echo "[Тест 5] Удаление валидного черновика delete_102 (moder=0, post=0)...\n";
$adId2 = 102;
$db->ads[$adId2] = [
    'id'         => $adId2,
    'chat_id'    => $authorChatId,
    'text'       => "Черновик для удаления 89991234567",
    'phone'      => "89991234567",
    'username'   => "test",
    'moder'      => 0,
    'post'       => 0,
    'date'       => date('Y-m-d H:i:s'),
    'pay_status' => 0,
];

$client->sentMessages = [];
$client->editedMessages = [];
$client->answers = [];

$update5 = makeCallbackUpdate("delete_{$adId2}", $userId, 'msg_draft_102', 'cb_102');
handleMaxUpdate($update5, $client, $db);

assert(!isset($db->ads[$adId2]), "Черновик должен быть удален из базы данных!");
assert(in_array($adId2, $db->deletedAds, true), "deleteAd должен быть вызван");

$lastEdit5 = end($client->editedMessages);
assert(!empty($lastEdit5), "editMessage должен быть вызван");
assert($lastEdit5['message_id'] === 'msg_draft_102', "Правильный message_id");
assert(empty($lastEdit5['keyboard']), "Кнопки удалены");
assert(str_contains($lastEdit5['text'], "Черновик объявления #102 удален"), "Текст подтверждения удаления");

echo "  -> OK: Черновик успешно удален, кнопки стерты из сообщения.\n\n";

// -----------------------------------------------------------------------------
// Тест 6: Попытка чужого пользователя выполнить действия с чужим объявлением
// -----------------------------------------------------------------------------
echo "[Тест 6] Попытка чужого пользователя удалить или опубликовать чужой черновик...\n";
$adId3 = 103;
$db->ads[$adId3] = [
    'id'         => $adId3,
    'chat_id'    => "999999", // Чужой автор
    'text'       => "Чужое объявление 89991234567",
    'phone'      => "89991234567",
    'username'   => "other",
    'moder'      => 0,
    'post'       => 0,
    'date'       => date('Y-m-d H:i:s'),
    'pay_status' => 0,
];

$client->answers = [];
$update6a = makeCallbackUpdate("publish_{$adId3}", $userId, 'msg_draft_103', 'cb_103a');
handleMaxUpdate($update6a, $client, $db);
assert($db->ads[$adId3]['moder'] === 0, "Чужой пользователь не может отправить чужое объявление на модерацию!");

$update6b = makeCallbackUpdate("delete_{$adId3}", $userId, 'msg_draft_103', 'cb_103b');
handleMaxUpdate($update6b, $client, $db);
assert(isset($db->ads[$adId3]), "Чужой пользователь не может удалить чужое объявление!");

echo "  -> OK: Действия чужого пользователя успешно заблокированы.\n\n";

echo "=========================================================\n";
echo "✅ ВСЕ 7 ТЕСТОВ ЗАЩИТЫ ОТ ДУБЛИКАТОВ И СТАТУСОВ ПРОЙДЕНЫ!\n";
