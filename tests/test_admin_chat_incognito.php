<?php
/**
 * test_admin_chat_incognito.php — Тестирование функционала инкогнито-диалога администратора с пользователем (Задача 07)
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../bot_handler.php';

$errors = [];

echo "=== 1. Проверка структуры методов Db.php для управления сессиями диалогов ===\n";
$dbReflection = new ReflectionClass('Db');
$requiredMethods = [
    'getActiveConversationByAdmin',
    'getActiveConversationByUser',
    'getConversationById',
    'startConversation',
    'updateConversationStatus',
    'closeConversation',
    'closeAllConversationsForUser',
    'closeAllConversationsForAdmin',
    'logConversationMessage',
    'getConversationMessages',
];

foreach ($requiredMethods as $method) {
    if (!$dbReflection->hasMethod($method)) {
        $errors[] = "В классе Db отсутствует метод {$method}";
        echo "[-] Db::{$method} НЕ НАЙДЕН\n";
    } else {
        echo "[+] Db::{$method} OK\n";
    }
}

echo "\n=== 2. Проверка функций клавиатур в keyboard.php ===\n";
$targetUserId = "777888999";
$adId = 105;

// Карточка модерации с кнопкой диалога
$cardKb = getMaxAdminCardKeyboard($adId, $targetUserId);
$payloadsCard = [];
foreach ($cardKb as $row) {
    foreach ($row as $btn) {
        $payloadsCard[] = $btn['payload'] ?? '';
    }
}
if (!in_array("cmd_reply_user_{$targetUserId}", $payloadsCard, true)) {
    $errors[] = "В getMaxAdminCardKeyboard отсутствует payload cmd_reply_user_{$targetUserId}";
    echo "[-] Кнопка 'Написать автору' по user_id не найдена\n";
} else {
    echo "[+] Кнопка 'Написать автору' (cmd_reply_user_{$targetUserId}) найдена в карточке модерации OK\n";
}

// Карточка модерации без явного user_id (фоллбэк на ad_id)
$cardKbFallback = getMaxAdminCardKeyboard($adId);
$payloadsCardFallback = [];
foreach ($cardKbFallback as $row) {
    foreach ($row as $btn) {
        $payloadsCardFallback[] = $btn['payload'] ?? '';
    }
}
if (!in_array("cmd_reply_ad_{$adId}", $payloadsCardFallback, true)) {
    $errors[] = "В getMaxAdminCardKeyboard отсутствует фоллбэк payload cmd_reply_ad_{$adId}";
    echo "[-] Фоллбэк кнопка 'Написать автору' по ad_id не найдена\n";
} else {
    echo "[+] Фоллбэк кнопка 'Написать автору' (cmd_reply_ad_{$adId}) найдена OK\n";
}

// Клавиатура администратора в режиме чата
$adminChatKb = getMaxAdminChatKeyboard($targetUserId);
if (empty($adminChatKb) || ($adminChatKb[0][0]['payload'] ?? '') !== "cmd_stopchat_{$targetUserId}") {
    $errors[] = "getMaxAdminChatKeyboard вернула неверный payload";
    echo "[-] getMaxAdminChatKeyboard FAILED\n";
} else {
    echo "[+] getMaxAdminChatKeyboard OK (payload: cmd_stopchat_{$targetUserId})\n";
}

// Клавиатура администратора после ответа пользователя
$adminAfterReplyKb = getMaxAdminChatAfterReplyKeyboard($targetUserId);
$afterReplyPayloads = [];
foreach ($adminAfterReplyKb as $row) {
    foreach ($row as $btn) {
        $afterReplyPayloads[] = $btn['payload'] ?? '';
    }
}
if (!in_array("cmd_reply_user_{$targetUserId}", $afterReplyPayloads, true) || !in_array("cmd_stopchat_{$targetUserId}", $afterReplyPayloads, true)) {
    $errors[] = "getMaxAdminChatAfterReplyKeyboard вернула неполный список кнопок";
    echo "[-] getMaxAdminChatAfterReplyKeyboard FAILED\n";
} else {
    echo "[+] getMaxAdminChatAfterReplyKeyboard OK (кнопки 'Написать еще' и 'Завершить диалог')\n";
}

// Клавиатура пользователя в режиме ответа
$userChatKb = getMaxUserChatKeyboard();
if (empty($userChatKb) || ($userChatKb[0][0]['payload'] ?? '') !== 'cmd_user_stopchat') {
    $errors[] = "getMaxUserChatKeyboard вернула неверный payload";
    echo "[-] getMaxUserChatKeyboard FAILED\n";
} else {
    echo "[+] getMaxUserChatKeyboard OK (payload: cmd_user_stopchat)\n";
}

echo "\n=== 3. Проверка форматирования карточки модерации в func.lib.php ===\n";
$dummyAd = [
    'id' => 77,
    'chat_id' => '554433221',
    'firstname' => 'Алексей',
    'username' => 'alex_test',
    'phone' => '+79991234567',
    'text' => 'Тестовый товар',
    'date' => '2026-05-18 10:00:00',
];
$adminCardText = formatAdminCardPost($dummyAd, 1, 'moderation');
if (!str_contains($adminCardText, '/reply_554433221')) {
    $errors[] = "В тексте карточки отсутствует кликабельная команда /reply_554433221";
    echo "[-] Команда /reply_554433221 не найдена в formatAdminCardPost\n";
} else {
    echo "[+] formatAdminCardPost содержит команду /reply_554433221 рядом с ID автора OK\n";
}

echo "\n=== 4. Проверка функций обработчика bot_handler.php ===\n";
$handlerFunctions = [
    'adminStartChatWithUser',
    'adminStopChat',
    'handleMaxUpdate',
];

foreach ($handlerFunctions as $fn) {
    if (!function_exists($fn)) {
        $errors[] = "Функция {$fn} не определена в bot_handler.php";
        echo "[-] Функция {$fn} НЕ НАЙДЕНА\n";
    } else {
        echo "[+] Функция {$fn} OK\n";
    }
}

echo "\n=== 5. Мок-тестирование полного цикла инкогнито-диалога ===\n";

class MockApiClient extends MaxApiClient {
    public array $sentMessages = [];
    public array $sentAnswers = [];

    public function __construct() {
        // Конструктор без обращения к реальному API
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
        $mid = 'mock_msg_' . mt_rand(1000, 9999);
        $this->sentMessages[] = [
            'chat_id' => (string)$target,
            'text'    => $text,
            'keyboard'=> $keyboard,
            'mid'     => $mid,
        ];
        return [
            'code' => 200,
            'data' => [
                'message' => [
                    'body' => ['mid' => $mid],
                ],
            ],
        ];
    }

    public function sendAnswer(string $callbackId, string $notification = '', array|bool|null $updatedMessage = null): array {
        $this->sentAnswers[] = [
            'callback_id' => $callbackId,
            'text'        => $notification,
        ];
        return ['code' => 200, 'success' => true];
    }
}

class MockDb extends Db {
    public array $commands = [];
    public array $conversations = [];
    public array $conversationMessages = [];
    private int $convSeq = 1;

    public function __construct() {
        // Конструктор без PDO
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

    public function registerOrUpdateUser(string|int $chat_id, ?string $name = null, ?string $username = null, ?string $phone = null): void {}

    public function countTodayAds(string|int $chat_id): int {
        return 0;
    }

    public function setCommand(string|int $chat_id, string $comand): void {
        $this->commands[(string)$chat_id] = $comand;
    }

    public function getUserCommand(string|int $chat_id): string {
        return $this->commands[(string)$chat_id] ?? '';
    }

    public function clearUserCommand(string|int $chat_id): void {
        unset($this->commands[(string)$chat_id]);
    }

    public function getDraftId(string|int $chat_id): ?int {
        return null;
    }

    public function getUserAds(string|int $chat_id, int $limit = 5): array {
        return [
            [
                'id' => 999,
                'chat_id' => (string)$chat_id,
                'firstname' => 'Тестовый',
                'lastname' => 'Пользователь',
                'username' => 'testuser',
            ]
        ];
    }

    public function getAdInfo(int $id): ?array {
        return [
            'id' => $id,
            'chat_id' => '555111',
            'firstname' => 'Автор',
            'username' => 'author_nick',
            'phone' => '+79998887766',
            'text' => 'Тестовое объявление',
        ];
    }

    public function startConversation(string|int $adminId, string|int $userId, ?int $adId = null): int {
        $id = $this->convSeq++;
        $this->conversations[$id] = [
            'id' => $id,
            'admin_id' => (string)$adminId,
            'user_id' => (string)$userId,
            'ad_id' => $adId,
            'status' => 'waiting_admin_input',
        ];
        return $id;
    }

    public function getActiveConversationByAdmin(string|int $adminId): ?array {
        foreach (array_reverse($this->conversations) as $c) {
            if ($c['admin_id'] === (string)$adminId && $c['status'] !== 'closed') {
                return $c;
            }
        }
        return null;
    }

    public function getActiveConversationByUser(string|int $userId): ?array {
        foreach (array_reverse($this->conversations) as $c) {
            if ($c['user_id'] === (string)$userId && $c['status'] !== 'closed') {
                return $c;
            }
        }
        return null;
    }

    public function updateConversationStatus(int $convId, string $status): bool {
        if (isset($this->conversations[$convId])) {
            $this->conversations[$convId]['status'] = $status;
            return true;
        }
        return false;
    }

    public function closeConversation(int $convId): bool {
        if (isset($this->conversations[$convId])) {
            $this->conversations[$convId]['status'] = 'closed';
            return true;
        }
        return false;
    }

    public function logConversationMessage(int $convId, string $senderRole, string|int $senderId, string $text): bool {
        $this->conversationMessages[] = [
            'conv_id' => $convId,
            'sender_role' => $senderRole,
            'sender_id' => (string)$senderId,
            'text' => $text,
        ];
        return true;
    }
}

$mockClient = new MockApiClient();
$mockDb = new MockDb();

$adminId = defined('MAX_ADMIN_USER_ID') && (int)MAX_ADMIN_USER_ID > 0 ? (string)MAX_ADMIN_USER_ID : '123456';
$userId = '999888';

echo "\n--- Шаг 5.1: Админ начинает диалог через команду /reply_{userId} ---\n";
$updateReplyCmd = [
    'update_type' => 'message_created',
    'message' => [
        'sender' => ['user_id' => $adminId, 'name' => 'Admin'],
        'recipient' => ['chat_type' => 'private'],
        'body' => ['text' => "/reply_{$userId}"],
    ],
];
handleMaxUpdate($updateReplyCmd, $mockClient, $mockDb);

$adminCmd = $mockDb->getUserCommand($adminId);
if ($adminCmd !== "/admin_chat_input_{$userId}") {
    $errors[] = "FSM состояние админа не установилось в /admin_chat_input_{$userId} (актуально: '{$adminCmd}')";
    echo "[-] Шаг 5.1 FAILED\n";
} else {
    echo "[+] Шаг 5.1 OK: Состояние админа: {$adminCmd}\n";
}

echo "\n--- Шаг 5.2: Админ пишет сообщение пользователю ---\n";
$updateAdminText = [
    'update_type' => 'message_created',
    'message' => [
        'sender' => ['user_id' => $adminId, 'name' => 'Admin'],
        'recipient' => ['chat_type' => 'private'],
        'body' => ['text' => "Здравствуйте! Уточните, пожалуйста, комплектность товара."],
    ],
];
handleMaxUpdate($updateAdminText, $mockClient, $mockDb);

// Проверяем, что пользователю отправлено анонимное сообщение от бота
$lastUserMsg = null;
foreach ($mockClient->sentMessages as $msg) {
    if ($msg['chat_id'] === $userId) {
        $lastUserMsg = $msg;
    }
}

if (!$lastUserMsg || !str_contains($lastUserMsg['text'], 'Сообщение от Администратора барахолки')) {
    $errors[] = "Пользователю не доставлено сообщение от Администратора";
    echo "[-] Шаг 5.2 FAILED\n";
} else {
    echo "[+] Шаг 5.2 OK: Пользователь получил анонимное сообщение: {$lastUserMsg['text']}\n";
}

$userCmd = $mockDb->getUserCommand($userId);
if (!str_starts_with($userCmd, '/user_chat_reply')) {
    $errors[] = "FSM состояние пользователя не переведено в /user_chat_reply (актуально: '{$userCmd}')";
    echo "[-] Шаг 5.2 (FSM юзера) FAILED\n";
} else {
    echo "[+] Шаг 5.2 OK: Состояние пользователя: {$userCmd}\n";
}

echo "\n--- Шаг 5.3: Пользователь отправляет ответное сообщение ---\n";
$updateUserReply = [
    'update_type' => 'message_created',
    'message' => [
        'sender' => ['user_id' => $userId, 'name' => 'Пользователь', 'username' => 'testuser'],
        'recipient' => ['chat_type' => 'private'],
        'body' => ['text' => "В комплекте есть коробка, зарядка и чек."],
    ],
];
handleMaxUpdate($updateUserReply, $mockClient, $mockDb);

// Проверяем, что админу доставлен ответ
$lastAdminMsg = null;
foreach ($mockClient->sentMessages as $msg) {
    if ($msg['chat_id'] === $adminId) {
        $lastAdminMsg = $msg;
    }
}

if (!$lastAdminMsg || !str_contains($lastAdminMsg['text'], 'В комплекте есть коробка')) {
    $errors[] = "Администратору не доставлен ответ пользователя";
    echo "[-] Шаг 5.3 FAILED\n";
} else {
    echo "[+] Шаг 5.3 OK: Администратор получил ответ: {$lastAdminMsg['text']}\n";
}

// Проверяем, что FSM состояние пользователя сброшено (защита от флуда)
$userCmdAfterReply = $mockDb->getUserCommand($userId);
if (!empty($userCmdAfterReply)) {
    $errors[] = "FSM состояние пользователя не сбросилось после ответа (актуально: '{$userCmdAfterReply}')";
    echo "[-] Шаг 5.3 (сброс состояния юзера) FAILED\n";
} else {
    echo "[+] Шаг 5.3 OK: Состояние пользователя очищено (спам заблокирован)\n";
}

echo "\n--- Шаг 5.4: Завершение диалога командой /stopchat ---\n";
$updateStopChat = [
    'update_type' => 'message_created',
    'message' => [
        'sender' => ['user_id' => $adminId, 'name' => 'Admin'],
        'recipient' => ['chat_type' => 'private'],
        'body' => ['text' => "/stopchat"],
    ],
];
handleMaxUpdate($updateStopChat, $mockClient, $mockDb);

$adminCmdAfterStop = $mockDb->getUserCommand($adminId);
$activeConv = $mockDb->getActiveConversationByAdmin($adminId);

if (!empty($adminCmdAfterStop) || ($activeConv !== null && $activeConv['status'] !== 'closed')) {
    $errors[] = "Диалог не был корректно закрыт после /stopchat";
    echo "[-] Шаг 5.4 FAILED\n";
} else {
    echo "[+] Шаг 5.4 OK: Сессия закрыта, FSM админа и пользователя очищены\n";
}

echo "\n--- Шаг 5.5: Тестирование завершения диалога пользователем по callback cmd_user_stopchat ---\n";
// Начинаем новый диалог
$mockDb->startConversation($adminId, $userId);
$mockDb->setCommand($adminId, "/admin_chat_waiting_{$userId}");
$mockDb->setCommand($userId, "/user_chat_reply");

$updateUserCallbackStop = [
    'update_type' => 'message_callback',
    'callback' => [
        'callback_id' => 'cb_stop_123',
        'payload' => 'cmd_user_stopchat',
        'user' => ['user_id' => $userId],
    ],
];
handleMaxUpdate($updateUserCallbackStop, $mockClient, $mockDb);

$activeConvUser = $mockDb->getActiveConversationByUser($userId);
if ($activeConvUser !== null && $activeConvUser['status'] !== 'closed') {
    $errors[] = "Сессия не закрылась после cmd_user_stopchat";
    echo "[-] Шаг 5.5 FAILED\n";
} else {
    echo "[+] Шаг 5.5 OK: Пользователь успешно завершил диалог через кнопку\n";
}

echo "\n============================================\n";
if (empty($errors)) {
    echo "✅ ВСЕ ТЕСТЫ ЗАДАЧИ 07 УСПЕШНО ПРОЙДЕНЫ! Ошибок нет.\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "- {$e}\n";
    }
    exit(1);
}
