<?php
/**
 * Обертка над PDO для работы с базой данных MySQL
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

class Db {
    private static ?Db $instance = null;
    protected ?PDO $dbh = null;
    private bool $connected = false;
    private string $lastError = '';

    public static function getInstance(): Db {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {
        $this->connect();
    }

    /**
     * Инициализация подключения к базе данных
     */
    protected function connect(): void {
        $host     = defined('DB_HOST') ? DB_HOST : (defined('HOST') ? HOST : 'localhost');
        $db       = defined('DB_NAME') ? DB_NAME : (defined('DB') ? DB : 'max_bd_baraholka');
        $username = defined('DB_USER') ? DB_USER : (defined('USERNAME') ? USERNAME : 'root');
        $password = defined('DB_PASS') ? DB_PASS : (defined('PASSWORD') ? PASSWORD : '');

        try {
            $dsn = "mysql:dbname={$db};host={$host};charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT            => 5,
            ];

            $this->dbh = new PDO($dsn, $username, $password, $options);
            $this->connected = true;
            $this->lastError = '';
        } catch (PDOException $e) {
            $this->connected = false;
            $this->lastError = $e->getMessage();
            $this->logError("Database connection failed: " . $e->getMessage());
        }
    }

    /**
     * Проверка активности подключения к БД
     */
    public function isConnected(): bool {
        if (!$this->connected || $this->dbh === null) {
            $this->connect();
        }
        return $this->connected && $this->dbh !== null;
    }

    /**
     * Получение последней ошибки БД
     */
    public function getLastError(): string {
        return $this->lastError;
    }

    /**
     * Выполнение SELECT или другого запроса с возвратом массива результатов
     */
    public function query(string $sql, array $params = []): array {
        if (!$this->isConnected()) {
            return [];
        }

        try {
            $sth = $this->dbh->prepare($sql);
            $sth->execute($params);
            return $sth->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $this->logError("Query error: {$e->getMessage()} | SQL: {$sql}");
            return [];
        }
    }

    /**
     * Выполнение запроса (INSERT, UPDATE, DELETE)
     */
    public function execute(string $sql, array $params = []): bool {
        if (!$this->isConnected()) {
            return false;
        }

        try {
            $sth = $this->dbh->prepare($sql);
            return $sth->execute($params);
        } catch (PDOException $e) {
            $this->logError("Execute error: {$e->getMessage()} | SQL: {$sql}");
            return false;
        }
    }

    /**
     * Получение нативного объекта PDO
     */
    public function getPdo(): ?PDO {
        return $this->dbh;
    }

    /**
     * Получение ID последней вставленной записи
     */
    public function lastInsertId(): ?string {
        if (!$this->isConnected()) {
            return null;
        }
        return $this->dbh->lastInsertId();
    }

    /**
     * Регистрация или обновление данных пользователя в реестре аудитории бота
     */
    public function registerOrUpdateUser(
        string|int $chatId,
        ?string $name = null,
        ?string $username = null,
        ?string $phone = null
    ): void {
        $chatIdStr = trim((string)$chatId);
        if ($chatIdStr === '') {
            return;
        }

        $nameVal = ($name !== null && trim($name) !== '') ? trim($name) : null;
        $userVal = ($username !== null && trim($username) !== '') ? ltrim(trim($username), '@') : null;
        $phoneVal = ($phone !== null && trim($phone) !== '') ? trim($phone) : null;

        $sql = "INSERT INTO bufer_baraholka_bot 
                    (chat_id, name, username, phone, comand, status, is_active, created_at, updated_at)
                VALUES 
                    (:chat_id, :name, :username, :phone, '', 1, 1, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    name = COALESCE(:name_up, name),
                    username = COALESCE(:username_up, username),
                    phone = COALESCE(:phone_up, phone),
                    is_active = 1,
                    updated_at = NOW()";

        $params = [
            ':chat_id'      => $chatIdStr,
            ':name'         => $nameVal,
            ':username'     => $userVal,
            ':phone'        => $phoneVal,
            ':name_up'      => $nameVal,
            ':username_up'  => $userVal,
            ':phone_up'     => $phoneVal,
        ];

        $this->execute($sql, $params);
    }

    /**
     * Установка команды / состояния пользователя (FSM)
     */
    public function setCommand(string|int $chat_id, string $comand): void {
        $check = $this->query("SELECT id FROM bufer_baraholka_bot WHERE chat_id = :chat_id", [':chat_id' => (string)$chat_id]);

        if (!empty($check)) {
            $this->execute("UPDATE bufer_baraholka_bot SET comand = :comand, updated_at = NOW() WHERE chat_id = :chat_id", [
                ':comand'  => $comand,
                ':chat_id' => (string)$chat_id,
            ]);
        } else {
            $this->execute("INSERT INTO bufer_baraholka_bot (chat_id, comand, status, is_active, created_at, updated_at) VALUES (:chat_id, :comand, 1, 1, NOW(), NOW())", [
                ':chat_id' => (string)$chat_id,
                ':comand'  => $comand,
            ]);
        }
    }

    /**
     * Получение текущего состояния пользователя
     */
    public function getUserCommand(string|int $chat_id): string {
        $res = $this->query("SELECT comand FROM bufer_baraholka_bot WHERE chat_id = :chat_id", [':chat_id' => (string)$chat_id]);
        return $res[0]['comand'] ?? '';
    }

    /**
     * Сброс состояния пользователя (очистка команды без удаления пользователя из базы)
     */
    public function clearUserCommand(string|int $chat_id): void {
        $this->execute(
            "UPDATE bufer_baraholka_bot SET comand = '', updated_at = NOW() WHERE chat_id = :chat_id",
            [':chat_id' => (string)$chat_id]
        );
    }

    /**
     * Поиск черновика объявления пользователя
     */
    public function getDraftId(string|int $chat_id): ?int {
        $res = $this->query("SELECT id FROM base_baraholka WHERE chat_id = :chat_id AND moder = 0 AND post = 0 ORDER BY id DESC LIMIT 1", [
            ':chat_id' => (string)$chat_id,
        ]);
        return isset($res[0]['id']) ? (int)$res[0]['id'] : null;
    }

    /**
     * Получение информации об объявлении
     */
    public function getAdInfo(int $id): ?array {
        if (!$id) return null;
        $res = $this->query("SELECT * FROM base_baraholka WHERE id = :id", [':id' => $id]);
        return $res[0] ?? null;
    }

    /**
     * Создание черновика объявления
     */
    public function createAd(
        string|int $chat_id,
        string $username,
        string $firstname,
        string $lastname,
        string $phone,
        string $text
    ): ?string {
        $sql = "INSERT INTO base_baraholka 
                (chat_id, username, firstname, lastname, phone, text, moder, post, date, pay_type, pay_comment, pay_status) 
                VALUES 
                (:chat_id, :username, :firstname, :lastname, :phone, :text, 0, 0, NOW(), 'free', NULL, 0)";

        $params = [
            ':chat_id'   => (string)$chat_id,
            ':username'  => $username,
            ':firstname' => $firstname,
            ':lastname'  => $lastname,
            ':phone'     => $phone,
            ':text'      => $text,
        ];

        if ($this->execute($sql, $params)) {
            return $this->lastInsertId();
        }
        return null;
    }

    /**
     * Проверка существования спарсенного сообщения в base_baraholka (защита от дублей)
     */
    public function isParsedMessageExists(string $sourceChannel, string $sourceMessageId): bool {
        if ($sourceChannel === '' || $sourceMessageId === '') {
            return false;
        }
        $res = $this->query(
            "SELECT id FROM base_baraholka WHERE source_channel = :channel AND source_message_id = :mid LIMIT 1",
            [
                ':channel' => $sourceChannel,
                ':mid'     => $sourceMessageId,
            ]
        );
        return !empty($res);
    }

    /**
     * Создание объявления, импортированного из донорского канала парсером
     *
     * @param array $data [source_channel, source_message_id, phone, text, moder]
     * @return int ID созданной записи или 0 при ошибке
     */
    public function createParsedAd(array $data): int {
        $sql = "INSERT INTO base_baraholka
                (chat_id, source_type, source_channel, source_message_id, username, firstname, lastname, phone, text, moder, post, date, pay_type, pay_comment, pay_status)
                VALUES
                ('parser', 'parser', :source_channel, :source_message_id, '', 'Канал-донор', '', :phone, :text, :moder, 0, NOW(), 'free', NULL, 0)";

        $params = [
            ':source_channel'    => (string)($data['source_channel'] ?? ''),
            ':source_message_id' => (string)($data['source_message_id'] ?? ''),
            ':phone'             => (string)($data['phone'] ?? ''),
            ':text'              => (string)($data['text'] ?? ''),
            ':moder'             => (int)($data['moder'] ?? 0),
        ];

        if ($this->execute($sql, $params)) {
            return (int)$this->lastInsertId();
        }
        return 0;
    }

    /**
     * Удаление объявления и связанных фото
     */
    public function deleteAd(int $id): void {
        if (!$id) return;
        $this->execute("DELETE FROM base_photo_baraholka WHERE id_base = :id", [':id' => $id]);
        $this->execute("DELETE FROM base_baraholka WHERE id = :id", [':id' => $id]);
    }

    /**
     * Добавление токена/ID фото к объявлению (с опциональным сохранением прямого URL фото)
     */
    public function addAdPhoto(int $ad_id, string $photo_id, ?string $photo_url = null): bool {
        if ($photo_url !== null && trim($photo_url) !== '') {
            $sql = "INSERT INTO base_photo_baraholka (id_base, photo_id, photo_url) VALUES (:id_base, :photo_id, :photo_url)";
            $res = $this->execute($sql, [
                ':id_base'   => $ad_id,
                ':photo_id'  => $photo_id,
                ':photo_url' => $photo_url,
            ]);
            if ($res) {
                return true;
            }
        }
        $sqlFallback = "INSERT INTO base_photo_baraholka (id_base, photo_id) VALUES (:id_base, :photo_id)";
        return $this->execute($sqlFallback, [
            ':id_base'  => $ad_id,
            ':photo_id' => $photo_id,
        ]);
    }

    /**
     * Получение фотографий объявления (включая photo_url)
     */
    public function getAdPhotos(int $ad_id): array {
        $res = $this->query("SELECT photo_id, photo_url FROM base_photo_baraholka WHERE id_base = :id", [':id' => $ad_id]);
        if (!empty($res)) {
            return $res;
        }
        // Fallback: если колонки photo_url еще нет в схеме
        return $this->query("SELECT photo_id FROM base_photo_baraholka WHERE id_base = :id", [':id' => $ad_id]);
    }

    /**
     * Получение количества фотографий объявления
     */
    public function countAdPhotos(int $ad_id): int {
        $res = $this->query("SELECT COUNT(*) as cnt FROM base_photo_baraholka WHERE id_base = :id", [':id' => $ad_id]);
        return (int)($res[0]['cnt'] ?? 0);
    }

    /**
     * Подсчет количества объявлений пользователя за текущие сутки (для проверки AD_DAILY_LIMIT)
     */
    public function countTodayAds(string|int $chat_id): int {
        $sql = "SELECT COUNT(*) as ad_count FROM base_baraholka 
                WHERE chat_id = :chat_id 
                  AND (moder IN (0, 1) OR post = 1) 
                  AND date >= CURDATE()";
        $res = $this->query($sql, [':chat_id' => (string)$chat_id]);
        return (int)($res[0]['ad_count'] ?? 0);
    }

    /**
     * Получение статистики активности пользователя по поданным объявлениям.
     * 
     * Возвращает количество поданных объявлений:
     * - за последние 3 дня (72 часа)
     * - за все время
     * 
     * Не учитывает незавершенные черновики (moder = 0 AND post = 0).
     *
     * @param string|int $chat_id ID пользователя в MAX
     * @return array{count_3days: int, count_total: int}
     */
    public function getUserAdStats(string|int $chat_id): array {
        $sql = "SELECT 
                    COUNT(CASE WHEN date >= NOW() - INTERVAL 3 DAY THEN 1 END) AS count_3days,
                    COUNT(*) AS count_total
                FROM base_baraholka 
                WHERE chat_id = :chat_id 
                  AND (moder IN (1, 2) OR post = 1)";
        $res = $this->query($sql, [':chat_id' => (string)$chat_id]);
        return [
            'count_3days' => (int)($res[0]['count_3days'] ?? 0),
            'count_total' => (int)($res[0]['count_total'] ?? 0),
        ];
    }

    /**
     * Обновление статуса модерации и публикации объявления
     *
     * @param int $id ID объявления
     * @param int $moder Статус модерации (0 - на модерации, 1 - одобрено, 2 - отклонено)
     * @param int $post Статус публикации (0 - не опубликовано, 1 - опубликовано)
     * @param string|null $publishedAt Дата и время публикации (при одобрении)
     * @return bool
     */
    public function setAdModeration(int $id, int $moder, int $post = 0, ?string $publishedAt = null): bool {
        if ($moder === 1 && $post === 1) {
            $publishedAt = $publishedAt ?? date('Y-m-d H:i:s');
            $res = $this->execute(
                "UPDATE base_baraholka SET moder = :moder, post = :post, published_at = :pub_at WHERE id = :id",
                [':moder' => $moder, ':post' => $post, ':pub_at' => $publishedAt, ':id' => $id]
            );
            if ($res) {
                return true;
            }
            // Fallback: если колонка published_at еще не добавлена на сервере — гарантированно обновляем moder и post
            return $this->execute(
                "UPDATE base_baraholka SET moder = :moder, post = :post WHERE id = :id",
                [':moder' => $moder, ':post' => $post, ':id' => $id]
            );
        }
        return $this->execute(
            "UPDATE base_baraholka SET moder = :moder, post = :post WHERE id = :id",
            [':moder' => $moder, ':post' => $post, ':id' => $id]
        );
    }

    /**
     * Сохранение ID опубликованного сообщения в канале MAX
     */
    public function saveChannelMessageId(int $id, string $messageId): bool {
        return $this->execute(
            "UPDATE base_baraholka SET channel_message_id = :msg_id WHERE id = :id",
            [':msg_id' => $messageId, ':id' => $id]
        );
    }

    /**
     * Поиск объявления по ID сообщения в канале MAX (channel_message_id)
     */
    public function getAdByChannelMessageId(string $messageId): ?array {
        $res = $this->query(
            "SELECT * FROM base_baraholka WHERE channel_message_id = :mid LIMIT 1",
            [':mid' => $messageId]
        );
        return $res[0] ?? null;
    }

    /**
     * Сохранение связки сообщения в таблице max_bot_messages
     */
    public function saveAdminMessage(int $postId, string $messageId, string $command): bool {
        return $this->execute(
            "INSERT INTO max_bot_messages (post_id, message_id, command) VALUES (:post_id, :msg_id, :command)",
            [':post_id' => $postId, ':msg_id' => $messageId, ':command' => $command]
        );
    }

    /**
     * Получение ID сообщения модерации
     */
    public function getAdminMessageId(int $postId, string $command): ?string {
        $res = $this->query(
            "SELECT message_id FROM max_bot_messages WHERE post_id = :post_id AND command = :command ORDER BY id DESC LIMIT 1",
            [':post_id' => $postId, ':command' => $command]
        );
        return $res[0]['message_id'] ?? null;
    }

    /**
     * Сохранение или обновление message_id карточки админа
     */
    public function saveAdminCardMessageId(int $postId, string $messageId): bool {
        $existing = $this->query(
            "SELECT id FROM max_bot_messages WHERE post_id = :post_id AND command = 'admin_card' LIMIT 1",
            [':post_id' => $postId]
        );
        if (!empty($existing)) {
            return $this->execute(
                "UPDATE max_bot_messages SET message_id = :mid, created_at = NOW() WHERE id = :id",
                [':mid' => $messageId, ':id' => $existing[0]['id']]
            );
        }
        return $this->execute(
            "INSERT INTO max_bot_messages (post_id, message_id, command, created_at) VALUES (:post_id, :mid, 'admin_card', NOW())",
            [':post_id' => $postId, ':mid' => $messageId]
        );
    }

    /**
     * Получение message_id карточки админа
     */
    public function getAdminCardMessageId(int $postId): ?string {
        $res = $this->query(
            "SELECT message_id FROM max_bot_messages WHERE post_id = :post_id AND command IN ('admin_card', 'admin_moderation') ORDER BY id DESC LIMIT 1",
            [':post_id' => $postId]
        );
        return $res[0]['message_id'] ?? null;
    }

    /**
     * Добавление объявления в очередь публикаций (list_message)
     */
    public function addToQueue(int $postId): bool {
        if ($this->isInQueue($postId)) {
            return true;
        }
        return $this->execute(
            "INSERT INTO list_message (post_id, date) VALUES (:post_id, NOW())",
            [':post_id' => $postId]
        );
    }

    /**
     * Удаление объявления из очереди публикаций
     */
    public function removeFromQueue(int $postId): bool {
        return $this->execute(
            "DELETE FROM list_message WHERE post_id = :post_id",
            [':post_id' => $postId]
        );
    }

    /**
     * Проверка нахождения объявления в очереди публикаций
     */
    public function isInQueue(int $postId): bool {
        $res = $this->query("SELECT id FROM list_message WHERE post_id = :post_id LIMIT 1", [':post_id' => $postId]);
        return !empty($res);
    }

    /**
     * Получение следующего ID объявления из очереди публикаций (FIFO)
     */
    public function getNextQueuePost(): ?int {
        $res = $this->query("SELECT post_id FROM list_message ORDER BY id ASC LIMIT 1");
        return isset($res[0]['post_id']) ? (int)$res[0]['post_id'] : null;
    }

    /**
     * Получение общего количества объявлений в очереди публикаций
     */
    public function getQueueCount(): int {
        $res = $this->query("SELECT COUNT(*) as cnt FROM list_message");
        return (int)($res[0]['cnt'] ?? 0);
    }

    /**
     * Получение позиции объявления в очереди (1-based)
     */
    public function getQueuePosition(int $postId): ?int {
        $entry = $this->query("SELECT id FROM list_message WHERE post_id = :post_id LIMIT 1", [':post_id' => $postId]);
        if (empty($entry)) {
            return null;
        }
        $targetId = (int)$entry[0]['id'];
        $res = $this->query("SELECT COUNT(*) as pos FROM list_message WHERE id <= :id", [':id' => $targetId]);
        return isset($res[0]['pos']) ? (int)$res[0]['pos'] : null;
    }

    /**
     * Получение всех готовых к публикации (moder = 1) и неопубликованных (post = 0) объявлений, еще не добавленных в очередь
     */
    public function getAllUnpublishedApprovedWithoutQueue(): array {
        return $this->query(
            "SELECT b.id, b.chat_id 
             FROM base_baraholka b 
             LEFT JOIN list_message lm ON b.id = lm.post_id 
             WHERE b.post = 0 AND b.moder = 1 AND lm.post_id IS NULL 
             ORDER BY b.id ASC"
        );
    }

    /**
     * Обновление текста объявления
     */
    public function updateAdText(int $postId, string $newText): bool {
        return $this->execute(
            "UPDATE base_baraholka SET text = :text WHERE id = :id",
            [':text' => $newText, ':id' => $postId]
        );
    }

    /**
     * Получение последних объявлений пользователя
     */
    public function getUserAds(string|int $chat_id, int $limit = 5): array {
        return $this->query(
            "SELECT * FROM base_baraholka WHERE chat_id = :chat_id ORDER BY id DESC LIMIT {$limit}",
            [':chat_id' => (string)$chat_id]
        );
    }

    /**
     * Получение активной сессии диалога для администратора
     */
    public function getActiveConversationByAdmin(string|int $adminId): ?array {
        $res = $this->query(
            "SELECT * FROM admin_conversations WHERE admin_id = :admin_id AND status != 'closed' ORDER BY id DESC LIMIT 1",
            [':admin_id' => (string)$adminId]
        );
        return $res[0] ?? null;
    }

    /**
     * Получение активной сессии диалога для пользователя
     */
    public function getActiveConversationByUser(string|int $userId): ?array {
        $res = $this->query(
            "SELECT * FROM admin_conversations WHERE user_id = :user_id AND status != 'closed' ORDER BY id DESC LIMIT 1",
            [':user_id' => (string)$userId]
        );
        return $res[0] ?? null;
    }

    /**
     * Получение данных сессии диалога по ее ID
     */
    public function getConversationById(int $convId): ?array {
        $res = $this->query(
            "SELECT * FROM admin_conversations WHERE id = :id LIMIT 1",
            [':id' => $convId]
        );
        return $res[0] ?? null;
    }

    /**
     * Создание новой сессии диалога между админом и пользователем
     */
    public function startConversation(string|int $adminId, string|int $userId, ?int $adId = null): int {
        // Закрываем предыдущие незавершенные сессии этого админа с этим пользователем
        $this->execute(
            "UPDATE admin_conversations SET status = 'closed' WHERE admin_id = :admin_id AND user_id = :user_id AND status != 'closed'",
            [':admin_id' => (string)$adminId, ':user_id' => (string)$userId]
        );

        $this->execute(
            "INSERT INTO admin_conversations (admin_id, user_id, ad_id, status, created_at) 
             VALUES (:admin_id, :user_id, :ad_id, 'waiting_admin_input', NOW())",
            [
                ':admin_id' => (string)$adminId,
                ':user_id'  => (string)$userId,
                ':ad_id'    => $adId,
            ]
        );

        return (int)($this->lastInsertId() ?? 0);
    }

    /**
     * Обновление статуса диалога
     */
    public function updateConversationStatus(int $convId, string $status): bool {
        return $this->execute(
            "UPDATE admin_conversations SET status = :status WHERE id = :id",
            [':status' => $status, ':id' => $convId]
        );
    }

    /**
     * Закрытие конкретной сессии диалога
     */
    public function closeConversation(int $convId): bool {
        return $this->execute(
            "UPDATE admin_conversations SET status = 'closed' WHERE id = :id",
            [':id' => $convId]
        );
    }

    /**
     * Закрытие всех активных диалогов пользователя
     */
    public function closeAllConversationsForUser(string|int $userId): bool {
        return $this->execute(
            "UPDATE admin_conversations SET status = 'closed' WHERE user_id = :user_id AND status != 'closed'",
            [':user_id' => (string)$userId]
        );
    }

    /**
     * Закрытие всех активных диалогов администратора
     */
    public function closeAllConversationsForAdmin(string|int $adminId): bool {
        return $this->execute(
            "UPDATE admin_conversations SET status = 'closed' WHERE admin_id = :admin_id AND status != 'closed'",
            [':admin_id' => (string)$adminId]
        );
    }

    /**
     * Логирование сообщения в историю диалога
     */
    public function logConversationMessage(int $convId, string $senderRole, string|int $senderId, string $text): bool {
        return $this->execute(
            "INSERT INTO admin_conversation_messages (conversation_id, sender_role, sender_id, message_text, created_at) 
             VALUES (:conv_id, :sender_role, :sender_id, :text, NOW())",
            [
                ':conv_id'     => $convId,
                ':sender_role' => $senderRole,
                ':sender_id'   => (string)$senderId,
                ':text'        => $text,
            ]
        );
    }

    /**
     * Получение истории сообщений диалога
     */
    public function getConversationMessages(int $convId, int $limit = 50): array {
        return $this->query(
            "SELECT * FROM admin_conversation_messages WHERE conversation_id = :conv_id ORDER BY id ASC LIMIT {$limit}",
            [':conv_id' => $convId]
        );
    }

    /**
     * Получение списка всех активных пользователей для рассылки
     */
    public function getActiveUsers(): array {
        return $this->query(
            "SELECT chat_id, name, username, phone FROM bufer_baraholka_bot WHERE is_active = 1 ORDER BY id ASC"
        );
    }

    /**
     * Деактивация пользователя (если он заблокировал бота или чат недоступен)
     */
    public function deactivateUser(string|int $chatId): bool {
        return $this->execute(
            "UPDATE bufer_baraholka_bot SET is_active = 0, updated_at = NOW() WHERE chat_id = :chat_id",
            [':chat_id' => (string)$chatId]
        );
    }

    /**
     * Создание новой записи рассылки (в статусе draft)
     */
    public function createBroadcast(
        string $message,
        string $mediaType = 'none',
        string $mediaToken = '',
        string $status = 'draft'
    ): ?int {
        $sql = "INSERT INTO broadcast_log 
                    (start_time, message, media_type, media_token, img, status, total_count, success_count, fail_count, created_at)
                VALUES 
                    (NOW(), :message, :media_type, :media_token, :img, :status, 0, 0, 0, NOW())";
        
        $params = [
            ':message'     => $message,
            ':media_type'  => $mediaType,
            ':media_token' => $mediaToken,
            ':img'         => $mediaToken,
            ':status'      => $status,
        ];

        if ($this->execute($sql, $params)) {
            $id = $this->lastInsertId();
            return $id ? (int)$id : null;
        }
        return null;
    }

    /**
     * Обновление медиа-вложения в рассылке
     */
    public function updateBroadcastMedia(int $id, string $mediaType, string $mediaToken): bool {
        return $this->execute(
            "UPDATE broadcast_log SET media_type = :media_type, media_token = :media_token, img = :img WHERE id = :id",
            [
                ':id'          => $id,
                ':media_type'  => $mediaType,
                ':media_token' => $mediaToken,
                ':img'         => $mediaToken,
            ]
        );
    }

    /**
     * Получение данных рассылки по ее ID
     */
    public function getBroadcastData(int $id): ?array {
        $res = $this->query("SELECT * FROM broadcast_log WHERE id = :id LIMIT 1", [':id' => $id]);
        return $res[0] ?? null;
    }

    /**
     * Обновление статуса рассылки
     */
    public function updateBroadcastStatus(int $id, string $status, ?int $totalCount = null): bool {
        if ($status === 'running') {
            if ($totalCount !== null) {
                return $this->execute(
                    "UPDATE broadcast_log SET status = :status, total_count = :total_count, start_time = NOW() WHERE id = :id",
                    [':status' => $status, ':total_count' => $totalCount, ':id' => $id]
                );
            }
            return $this->execute(
                "UPDATE broadcast_log SET status = :status, start_time = NOW() WHERE id = :id",
                [':status' => $status, ':id' => $id]
            );
        }

        if ($totalCount !== null) {
            return $this->execute(
                "UPDATE broadcast_log SET status = :status, total_count = :total_count WHERE id = :id",
                [':status' => $status, ':total_count' => $totalCount, ':id' => $id]
            );
        }

        return $this->execute(
            "UPDATE broadcast_log SET status = :status WHERE id = :id",
            [':status' => $status, ':id' => $id]
        );
    }

    /**
     * Проверка, была ли рассылка отменена (status = 'cancelled')
     */
    public function isBroadcastCancelled(int $id): bool {
        $res = $this->query("SELECT status FROM broadcast_log WHERE id = :id LIMIT 1", [':id' => $id]);
        return isset($res[0]['status']) && $res[0]['status'] === 'cancelled';
    }

    /**
     * Фиксация результатов выполнения рассылки
     */
    public function updateBroadcastResult(
        int $id,
        int $successCount,
        int $failCount,
        ?string $error = null,
        string $status = 'completed'
    ): bool {
        return $this->execute(
            "UPDATE broadcast_log 
             SET end_time = NOW(), success_count = :success, fail_count = :fail, error = :error, status = :status 
             WHERE id = :id",
            [
                ':id'      => $id,
                ':success' => $successCount,
                ':fail'    => $failCount,
                ':error'   => $error,
                ':status'  => $status,
            ]
        );
    }

    /**
     * Получение текущей активной выполняющейся рассылки
     */
    public function getActiveRunningBroadcast(): ?array {
        $res = $this->query("SELECT * FROM broadcast_log WHERE status = 'running' ORDER BY id DESC LIMIT 1");
        return $res[0] ?? null;
    }

    /**
     * Сохранение вердикта ИИ-модерации для объявления
     */
    public function saveAiVerdict(int $adId, string $verdict, ?string $comment = null, ?float $confidence = null): void {
        $this->execute(
            "UPDATE base_baraholka 
             SET ai_verdict = :verdict, 
                 ai_comment = :comment, 
                 ai_confidence = :confidence 
             WHERE id = :id",
            [
                ':id'         => $adId,
                ':verdict'    => $verdict,
                ':comment'    => $comment,
                ':confidence' => $confidence,
            ]
        );
    }

    /**
     * Сохранение идентификатора и ссылки на оплату ЮKassa
     */
    public function saveYookassaPayment(int $adId, string $paymentId, string $paymentUrl): void {
        $this->execute(
            "UPDATE base_baraholka 
             SET yookassa_payment_id = :payment_id, 
                 yookassa_payment_url = :payment_url 
             WHERE id = :id",
            [
                ':id'          => $adId,
                ':payment_id'  => $paymentId,
                ':payment_url' => $paymentUrl,
            ]
        );
    }

    /**
     * Обновление статуса оплаты объявления
     */
    public function setAdPaymentStatus(int $adId, int $payStatus, string $payType = 'commercial_paid'): void {
        $this->execute(
            "UPDATE base_baraholka 
             SET pay_status = :pay_status, 
                 pay_type = :pay_type 
             WHERE id = :id",
            [
                ':id'         => $adId,
                ':pay_status' => $payStatus,
                ':pay_type'   => $payType,
            ]
        );
    }

    /**
     * Поиск объявления по ID платежа в ЮKassa
     */
    public function getAdByYookassaPaymentId(string $paymentId): ?array {
        $res = $this->query(
            "SELECT * FROM base_baraholka WHERE yookassa_payment_id = :payment_id LIMIT 1",
            [':payment_id' => $paymentId]
        );
        return $res[0] ?? null;
    }

    /**
     * Запись удаленного комментария в журнал автомодерации
     *
     * @param string $chatId ID чата/ветки в MAX
     * @param string $messageId ID удаленного сообщения (mid)
     * @param string $userId ID автора комментария
     * @param string|null $userName Имя пользователя
     * @param string|null $username Никнейм пользователя
     * @param string $messageText Исходный текст сообщения
     * @param string $matchedWord Обнаруженное стоп-слово
     * @param string $category Категория нарушения
     * @return bool
     */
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
        return $this->execute(
            "INSERT INTO comments_moderation_log 
                (chat_id, message_id, user_id, user_name, username, message_text, matched_word, category, deleted_at)
             VALUES 
                (:chat_id, :message_id, :user_id, :user_name, :username, :message_text, :matched_word, :category, NOW())",
            [
                ':chat_id'      => $chatId,
                ':message_id'   => $messageId,
                ':user_id'      => $userId,
                ':user_name'    => $userName,
                ':username'     => $username,
                ':message_text' => $messageText,
                ':matched_word' => $matchedWord,
                ':category'     => $category,
            ]
        );
    }

    /**
     * Проверка доступности слота платного закрепления в канале MAX
     * Слот свободен (true), если:
     * 1) Нет активного опубликованного закрепа (pin_status = 'active' AND pin_until > NOW())
     * 2) Нет оплаченного закрепа в очереди (pin_status = 'paid')
     * 3) Нет активной брони слота младше 15 минут (pin_status = 'pending_payment' AND pin_reserved_at >= NOW() - 15m)
     *
     * @return bool true если слот свободен для покупки, false если занят
     */
    public function isPinSlotAvailable(): bool {
        $sql = "SELECT id, pin_status, pin_until, pin_reserved_at
                FROM base_baraholka
                WHERE 
                    (pin_status = 'active' AND pin_until > NOW())
                    OR (pin_status = 'paid')
                    OR (pin_status = 'pending_payment' AND pin_reserved_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE))
                LIMIT 1";
        $res = $this->query($sql);
        return empty($res);
    }

    /**
     * Получение текущего активного закрепа
     */
    public function getActivePin(): ?array {
        $sql = "SELECT * FROM base_baraholka 
                WHERE pin_status = 'active' AND pin_until > NOW() 
                ORDER BY id DESC LIMIT 1";
        $res = $this->query($sql);
        return $res[0] ?? null;
    }

    /**
     * Атомарная установка статуса проверки закрепа для предотвращения Race Condition / Double-Click
     */
    public function setPinChecking(int $adId): bool {
        if (!$this->isConnected()) {
            $this->connect();
            if (!$this->isConnected()) {
                return false;
            }
        }
        try {
            $sql = "UPDATE base_baraholka 
                    SET pay_type = 'pin_checking' 
                    WHERE id = :id 
                      AND (pay_type IS NULL OR pay_type = '' OR pay_type = 'free')
                      AND pay_status = 0";
            $stmt = $this->dbh->prepare($sql);
            $stmt->execute([':id' => $adId]);
            return $stmt->rowCount() > 0;
        } catch (PDOException $e) {
            $this->logError("setPinChecking error: {$e->getMessage()} | adId: {$adId}");
            return false;
        }
    }

    /**
     * Сброс статуса проверки закрепа обратно в 'free'
     */
    public function resetPinChecking(int $adId): bool {
        $sql = "UPDATE base_baraholka 
                SET pay_type = 'free' 
                WHERE id = :id 
                  AND pay_type = 'pin_checking'";
        return $this->execute($sql, [':id' => $adId]);
    }

    /**
     * Бронирование слота закрепа на 15 минут при выставлении счета через MCP
     */
    public function reservePinSlot(int $adId, int $hours, float $price, string $mcpPaymentId, string $mcpPaymentUrl): bool {
        $sql = "UPDATE base_baraholka SET
                    pin_duration_hours = :hours,
                    pin_price          = :price,
                    pin_status         = 'pending_payment',
                    pin_reserved_at    = NOW(),
                    pay_type           = 'pin_pending',
                    pay_status         = 0,
                    mcp_payment_id     = :payment_id,
                    mcp_payment_url    = :payment_url
                WHERE id = :id";
        return $this->execute($sql, [
            ':id'          => $adId,
            ':hours'       => $hours,
            ':price'       => $price,
            ':payment_id'  => $mcpPaymentId,
            ':payment_url' => $mcpPaymentUrl,
        ]);
    }

    /**
     * Отмена брони слота закрепа автором или по таймауту
     */
    public function cancelPinReservation(int $adId): bool {
        $sql = "UPDATE base_baraholka SET
                    pin_status = 'cancelled',
                    pay_type   = 'free'
                WHERE id = :id AND pin_status = 'pending_payment'";
        return $this->execute($sql, [':id' => $adId]);
    }

    /**
     * Установка статуса успешной оплаты закрепа
     */
    public function setPinPaid(int $adId): bool {
        $sql = "UPDATE base_baraholka SET
                    pin_status = 'paid',
                    pay_status = 1,
                    pay_type   = 'pin_paid'
                WHERE id = :id";
        return $this->execute($sql, [':id' => $adId]);
    }

    /**
     * Активация закрепа в канале при публикации администратором
     */
    public function activatePin(int $adId, string $messageId, int $hours): bool {
        $sql = "UPDATE base_baraholka SET
                    pin_status        = 'active',
                    pinned_message_id = :mid,
                    pinned_at         = NOW(),
                    pin_until         = DATE_ADD(NOW(), INTERVAL :hours HOUR),
                    post              = 1,
                    moder             = 1,
                    published_at      = NOW()
                WHERE id = :id";
        return $this->execute($sql, [
            ':id'    => $adId,
            ':mid'   => $messageId,
            ':hours' => $hours,
        ]);
    }

    /**
     * Получение просроченных закрепов для снятия кроном
     */
    public function getExpiredPins(): array {
        $sql = "SELECT id, chat_id, pinned_message_id, pin_duration_hours, pin_until
                FROM base_baraholka
                WHERE pin_status = 'active' AND pin_until <= NOW()";
        return $this->query($sql);
    }

    /**
     * Пометка закрепа как истекшего
     */
    public function markPinExpired(int $adId): bool {
        $sql = "UPDATE base_baraholka SET pin_status = 'expired' WHERE id = :id";
        return $this->execute($sql, [':id' => $adId]);
    }

    /**
     * Поиск объявления по ID платежа MCP ЮKassa
     */
    public function getAdByMcpPaymentId(string $paymentId): ?array {
        $sql = "SELECT * FROM base_baraholka WHERE mcp_payment_id = :payment_id LIMIT 1";
        $res = $this->query($sql, [':payment_id' => $paymentId]);
        return $res[0] ?? null;
    }

    /**
     * Получение объявлений с ожидающей оплатой MCP-закрепа (бронь не старше 15 минут)
     *
     * @param int $limit Максимальное количество записей за один проход
     * @return array
     */
    public function getPendingMcpPinAds(int $limit = 10): array {
        $limit = max(1, $limit);
        $sql = "SELECT * FROM base_baraholka
                WHERE pin_status = 'pending_payment'
                  AND mcp_payment_id IS NOT NULL
                  AND mcp_payment_id != ''
                  AND pin_reserved_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                ORDER BY id ASC
                LIMIT {$limit}";
        return $this->query($sql);
    }

    /**
     * Сброс всех активных, оплаченных и ожидающих оплаты закрепов (для админ-команды /unpin)
     *
     * @return array{reset_count: int, expired_count: int, cancelled_count: int, pinned_message_ids: array<int, string>}
     */
    public function resetAllActiveAndPendingPins(): array {
        $sql = "SELECT id, pin_status, pinned_message_id
                FROM base_baraholka
                WHERE pin_status IN ('active', 'paid', 'pending_payment')";
        $rows = $this->query($sql);

        if (empty($rows)) {
            return [
                'reset_count'        => 0,
                'expired_count'      => 0,
                'cancelled_count'    => 0,
                'pinned_message_ids' => [],
            ];
        }

        $expiredCount = 0;
        $cancelledCount = 0;
        $pinnedMessageIds = [];

        foreach ($rows as $row) {
            $status = (string)($row['pin_status'] ?? '');
            if ($status === 'active' || $status === 'paid') {
                $expiredCount++;
            } elseif ($status === 'pending_payment') {
                $cancelledCount++;
            }

            $mid = trim((string)($row['pinned_message_id'] ?? ''));
            if ($mid !== '' && !in_array($mid, $pinnedMessageIds, true)) {
                $pinnedMessageIds[] = $mid;
            }
        }

        if ($expiredCount > 0) {
            $this->execute(
                "UPDATE base_baraholka SET pin_status = 'expired' WHERE pin_status IN ('active', 'paid')"
            );
        }

        if ($cancelledCount > 0) {
            $this->execute(
                "UPDATE base_baraholka SET pin_status = 'cancelled', pay_type = 'free' WHERE pin_status = 'pending_payment'"
            );
        }

        return [
            'reset_count'        => count($rows),
            'expired_count'      => $expiredCount,
            'cancelled_count'    => $cancelledCount,
            'pinned_message_ids' => $pinnedMessageIds,
        ];
    }

    /**
     * Проверяет, нужно ли отправлять пользователю ежедневную реферальную просьбу
     * после публикации объявления (не более 1 раза в сутки по Europe/Moscow),
     * и атомарно фиксирует факт отправки в bufer_baraholka_bot.
     */
    public function shouldSendDailyReferralPrompt(string|int $chatId): bool {
        if (!$this->isConnected()) {
            return false;
        }

        $chatIdStr = (string)$chatId;
        if ($chatIdStr === '') {
            return false;
        }

        $tzName = (defined('BOT_TIMEZONE') && !empty(BOT_TIMEZONE)) ? (string)BOT_TIMEZONE : 'Europe/Moscow';
        $tzLocal = new \DateTimeZone($tzName);
        $tzUtc = new \DateTimeZone('UTC');
        $nowLocal = new \DateTimeImmutable('now', $tzLocal);
        $todayLocal = $nowLocal->format('Y-m-d');
        $startUtc = $nowLocal->setTime(0, 0, 0)->setTimezone($tzUtc)->format('Y-m-d H:i:s');
        $endUtc = $nowLocal->setTime(23, 59, 59)->setTimezone($tzUtc)->format('Y-m-d H:i:s');

        $rows = $this->query(
            "SELECT COUNT(*) AS cnt
             FROM base_baraholka
             WHERE chat_id = :chat_id
               AND post = 1
               AND published_at BETWEEN :start_utc AND :end_utc",
            [
                ':chat_id'   => $chatIdStr,
                ':start_utc' => $startUtc,
                ':end_utc'   => $endUtc,
            ]
        );
        $cnt = (int)($rows[0]['cnt'] ?? 0);
        if ($cnt > 1) {
            return false;
        }

        try {
            $sth = $this->dbh->prepare(
                "SELECT last_referral_prompt_date FROM bufer_baraholka_bot WHERE chat_id = :chat_id LIMIT 1"
            );
            $sth->execute([':chat_id' => $chatIdStr]);
            $userRow = $sth->fetch(PDO::FETCH_ASSOC);

            if ($userRow === false) {
                return ($cnt === 1);
            }

            $lastDate = $userRow['last_referral_prompt_date'] ?? null;
            if ($lastDate === $todayLocal) {
                return false;
            }

            $updateSth = $this->dbh->prepare(
                "UPDATE bufer_baraholka_bot
                 SET last_referral_prompt_date = :today_local_set
                 WHERE chat_id = :chat_id
                   AND (last_referral_prompt_date IS NULL OR last_referral_prompt_date < :today_local_cmp)"
            );
            $updateSth->execute([
                ':today_local_set' => $todayLocal,
                ':today_local_cmp' => $todayLocal,
                ':chat_id'         => $chatIdStr,
            ]);

            return ($updateSth->rowCount() > 0);
        } catch (\PDOException $e) {
            $sqlState = (string)$e->getCode();
            $msg = $e->getMessage();
            if ($sqlState === '42S22' || str_contains($msg, 'Unknown column')) {
                $this->logError("Warning (shouldSendDailyReferralPrompt fallback): " . $msg);
                return ($cnt === 1);
            }
            $this->logError("shouldSendDailyReferralPrompt error: " . $msg);
            return false;
        }
    }

    /**
     * Логирование ошибок БД
     */
    private function logError(string $message): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'db_errors.log';
        $time = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[{$time}] {$message}\n", FILE_APPEND);
    }
}
