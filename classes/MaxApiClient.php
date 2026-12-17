<?php
/**
 * Клиент для взаимодействия с REST API мессенджера MAX
 * Документация API: https://dev.max.ru/docs-api
 * Лимит скорости: до 30 RPS
 */

class MaxApiClient {
    private string $token;
    private string $apiUrl;

    public function __construct(?string $token = null, ?string $apiUrl = null) {
        $this->token  = $token ?? (defined('MAX_BOT_TOKEN') ? MAX_BOT_TOKEN : '');
        $this->apiUrl = rtrim($apiUrl ?? (defined('MAX_API_URL') ? MAX_API_URL : 'https://platform-api2.max.ru'), '/');
    }

    /**
     * Базовый метод отправки HTTP-запросов к API MAX
     *
     * @param string $httpMethod GET|POST|PUT|DELETE|PATCH
     * @param string $endpoint   Относительный путь (напр. /messages)
     * @param array  $queryParams Параметры URL query строки
     * @param array|null $body   Тело запроса (ассоциативный массив для JSON)
     * @param array  $headers    Дополнительные заголовки
     * @return array ['ok' => bool, 'code' => int, 'data' => mixed, 'error' => ?string]
     */
    public function request(
        string $httpMethod,
        string $endpoint,
        array $queryParams = [],
        ?array $body = null,
        array $headers = []
    ): array {
        $endpoint = '/' . ltrim($endpoint, '/');
        $url = $this->apiUrl . $endpoint;

        if (!empty($queryParams)) {
            $url .= '?' . http_build_query($queryParams);
        }

        $defaultHeaders = [
            'Authorization: ' . $this->token,
            'Accept: application/json',
        ];

        if ($body !== null) {
            $defaultHeaders[] = 'Content-Type: application/json';
        }

        $allHeaders = array_merge($defaultHeaders, $headers);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($httpMethod));
        curl_setopt($ch, CURLOPT_HTTPHEADER, $allHeaders);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 60);
        $sslVerify = defined('MAX_SSL_VERIFY') ? (bool)MAX_SSL_VERIFY : (PHP_OS_FAMILY !== 'Windows');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
        }

        $responseRaw = curl_exec($ch);
        $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError   = curl_error($ch);
        curl_close($ch);

        if ($responseRaw === false) {
            $this->logError("cURL Error: {$curlError} | Method: {$httpMethod} {$url}");
            return [
                'ok'    => false,
                'code'  => $httpCode,
                'data'  => null,
                'error' => $curlError,
            ];
        }

        $responseData = json_decode($responseRaw, true);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'ok'    => true,
                'code'  => $httpCode,
                'data'  => $responseData,
                'error' => null,
            ];
        }

        $errorMessage = $responseData['message'] ?? $responseData['error'] ?? "HTTP error {$httpCode}";
        $this->logError("API Error {$httpCode}: {$errorMessage} | Raw: {$responseRaw} | URL: {$url}");

        return [
            'ok'    => false,
            'code'  => $httpCode,
            'data'  => $responseData,
            'error' => $errorMessage,
        ];
    }

    /**
     * Получение информации о боте (GET /me)
     */
    public function getMe(): array {
        return $this->request('GET', '/me');
    }

    /**
     * Получение событий через Long Polling (GET /updates)
     *
     * @param int|null $marker Маркер следующей страницы
     * @param int $limit Максимальное число событий (1-1000)
     * @param int $timeout Таймаут удержания соединения сервером в сек (0-90)
     * @param array $types Типы ожидаемых событий
     */
    public function getUpdates(?int $marker = null, int $limit = 100, int $timeout = 30, array $types = []): array {
        $params = [
            'limit'   => $limit,
            'timeout' => $timeout,
        ];

        if ($marker !== null) {
            $params['marker'] = $marker;
        }

        if (!empty($types)) {
            $params['types'] = implode(',', $types);
        }

        return $this->request('GET', '/updates', $params);
    }

    /**
     * Регистрация Webhook (POST /subscriptions)
     *
     * @param string $url HTTPS URL вашего endpoint (порт 443)
     * @param array $updateTypes Массив типов событий
     * @param string|null $secret Секретный токен для проверки X-Max-Bot-Api-Secret
     */
    public function subscribeWebhook(string $url, array $updateTypes = [], ?string $secret = null): array {
        $body = ['url' => $url];
        if (!empty($updateTypes)) {
            $body['update_types'] = $updateTypes;
        }
        if (!empty($secret)) {
            $body['secret'] = $secret;
        }

        return $this->request('POST', '/subscriptions', [], $body);
    }

    /**
     * Получение текущих активных подписок Webhook (GET /subscriptions)
     */
    public function getSubscriptions(): array {
        return $this->request('GET', '/subscriptions');
    }

    /**
     * Удаление подписки Webhook (DELETE /subscriptions?url=...)
     */
    public function deleteSubscriptions(string $url): array {
        return $this->request('DELETE', '/subscriptions', ['url' => $url]);
    }

    /**
     * Отправка сообщения пользователю или в чат/канал (POST /messages)
     *
     * @param int|string $target Числовой ID получателя (по умолчанию user_id)
     * @param string $text Текст сообщения (до 4000 символов)
     * @param array $keyboard Кнопки клавиатуры [[button1, button2], ...]
     * @param array $attachments Дополнительные вложения (медиа и т.д.)
     * @param string $format 'html' или 'markdown'
     * @param bool $notify Отправлять push-уведомление
     * @param bool $isChat Если true, параметр отправляется как chat_id, иначе user_id
     */
    public function sendMessage(
        int|string $target,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true,
        bool $isChat = false
    ): array {
        $queryParams = [];
        if ($isChat) {
            $queryParams['chat_id'] = $target;
        } else {
            $queryParams['user_id'] = $target;
        }

        if (!empty($keyboard)) {
            $attachments[] = [
                'type' => 'inline_keyboard',
                'payload' => [
                    'buttons' => $keyboard,
                ],
            ];
        }

        $body = [
            'text'   => $text,
            'notify' => $notify,
        ];
        if ($format !== '') {
            $body['format'] = $format;
        }

        if (!empty($attachments)) {
            $body['attachments'] = $attachments;
        }

        return $this->request('POST', '/messages', $queryParams, $body);
    }

    /**
     * Отправка сообщения в групповой чат или канал (POST /messages?chat_id=...)
     */
    public function sendToChat(
        int|string $chatId,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true
    ): array {
        return $this->sendMessage($chatId, $text, $keyboard, $attachments, $format, $notify, true);
    }

    /**
     * Отправка сообщения в личные сообщения пользователю (POST /messages?user_id=...)
     */
    public function sendToUser(
        int|string $userId,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true
    ): array {
        return $this->sendMessage($userId, $text, $keyboard, $attachments, $format, $notify, false);
    }

    /**
     * Редактирование ранее отправленного сообщения (PUT /messages?message_id=...)
     *
     * @param string $messageId Идентификатор редактируемого сообщения (mid)
     * @param string $text Новый текст сообщения
     * @param array $keyboard Новая клавиатура (если передать пустой массив, кнопки удаляются)
     * @param array $attachments Вложения (фотографии и т.д.)
     * @param string $format 'html' или 'markdown'
     * @return array ['ok' => bool, 'code' => int, 'data' => mixed, 'error' => ?string]
     */
    public function editMessage(
        string $messageId,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html'
    ): array {
        $queryParams = ['message_id' => $messageId];

        if (!empty($keyboard)) {
            $attachments[] = [
                'type' => 'inline_keyboard',
                'payload' => [
                    'buttons' => $keyboard,
                ],
            ];
        }

        $body = [
            'text' => $text,
        ];
        if ($format !== '') {
            $body['format'] = $format;
        }

        // Вложения (включая фото или пустой массив для удаления старых интерактивных элементов)
        $body['attachments'] = $attachments;

        return $this->request('PUT', '/messages', $queryParams, $body);
    }

    /**
     * Получение информации о сообщении (GET /messages?message_id=...)
     *
     * @param string $messageId Идентификатор сообщения (mid)
     * @return array
     */
    public function getMessage(string $messageId): array {
        return $this->request('GET', '/messages', ['message_id' => $messageId]);
    }

    /**
     * Удаление сообщения (DELETE /messages?message_id=...&chat_id=...)
     *
     * @param string $messageId Идентификатор удаляемого сообщения
     * @param string|int|null $chatId Опциональный ID чата/канала
     * @return array
     */
    public function deleteMessage(string $messageId, string|int|null $chatId = null): array {
        $params = ['message_id' => $messageId];
        if (!empty($chatId)) {
            $params['chat_id'] = (string)$chatId;
        }

        $res = $this->request('DELETE', '/messages', $params);

        // Если вызов с chat_id вернул ошибку, пробуем повторный запрос только с message_id
        if (empty($res['ok']) && !empty($chatId)) {
            $fallbackRes = $this->request('DELETE', '/messages', ['message_id' => $messageId]);
            if (!empty($fallbackRes['ok'])) {
                return $fallbackRes;
            }
        }

        return $res;
    }

    /**
     * Получение комментария к посту в канале по его ID (GET /messages/{messageId}/comments/{commentId})
     * Согласно официальной спецификации MAX API:
     * https://dev.max.ru/docs-api/methods/GET/messages/-messageId-/comments/-commentId-
     * Возвращает информацию о комментарии и его авторе (объект sender).
     *
     * @param string $postId Идентификатор поста (post_id)
     * @param string $commentId Идентификатор комментария (commentId / mid)
     * @return array
     */
    public function getComment(string $postId, string $commentId): array {
        $endpoint = '/messages/' . rawurlencode($postId) . '/comments/' . rawurlencode($commentId);
        return $this->request('GET', $endpoint);
    }

    /**
     * Удаление комментария к посту в канале (DELETE /messages/{messageId}/comments?comment_id=...)
     * Согласно официальной спецификации MAX API (Раздел «Модерация комментариев»):
     * https://dev.max.ru/docs-api/methods/DELETE/messages/-messageId-/comments
     *
     * @param string $postId Идентификатор поста (post_id)
     * @param string $commentId Идентификатор комментария (mid)
     * @return array
     */
    public function deleteComment(string $postId, string $commentId): array {
        $endpoint = '/messages/' . rawurlencode($postId) . '/comments';
        $res = $this->request('DELETE', $endpoint, ['comment_id' => $commentId]);

        // Фоллбэк: если первый метод вернул ошибку, пробуем альтернативный /comments/{commentId}
        if (empty($res['ok']) && empty($res['data']['success'])) {
            $altRes = $this->request('DELETE', '/comments/' . rawurlencode($commentId));
            if (!empty($altRes['ok']) || !empty($altRes['data']['success'])) {
                return $altRes;
            }
        }

        return $res;
    }

    /**
     * Отправка нативной карточки контакта пользователю (POST /messages с вложением contact)
     * Клиент MAX отображает карточку с кнопкой «Написать», позволяя начать чат без добавления в контакты.
     *
     * @param int|string $target ID получателя (user_id)
     * @param string $text Сопроводительный текст сообщения
     * @param int|string $contactId ID контакта в MAX (user_id продавца)
     * @param string $contactName Отображаемое имя контакта
     * @param array $keyboard Опциональная inline-клавиатура
     * @return array
     */
    public function sendContact(
        int|string $target,
        string $text,
        int|string $contactId,
        string $contactName = 'Продавец',
        array $keyboard = []
    ): array {
        $attachments = [
            [
                'type' => 'contact',
                'payload' => [
                    'name'       => $contactName,
                    'contact_id' => (string)$contactId,
                ],
            ],
        ];

        return $this->sendMessage($target, $text, $keyboard, $attachments, 'html');
    }

    /**
     * Отправка ответа на callback кнопку (POST /answers?callback_id=...)
     *
     * @param string $callbackId Идентификатор нажатой кнопки
     * @param string $notification Всплывающий текст для пользователя
     * @param array|null $updatedMessage Обновленное тело сообщения (если нужно изменить сообщение)
     */
    public function sendAnswer(string $callbackId, string $notification = '', array|bool|null $updatedMessage = null): array {
        $body = [];
        if (!empty($notification)) {
            $body['notification'] = $notification;
        }
        if (is_array($updatedMessage)) {
            $body['message'] = $updatedMessage;
        }

        return $this->request('POST', '/answers', ['callback_id' => $callbackId], $body);
    }

    /**
     * Загрузка медиафайла в MAX API (POST /uploads + POST UPLOAD_URL)
     *
     * @param string $filePath Путь к файлу на диске
     * @param string $type image|video|audio|file
     * @return array ['ok' => bool, 'token' => ?string, 'error' => ?string]
     */
    public function uploadFile(string $filePath, string $type = 'image'): array {
        if (!file_exists($filePath)) {
            return ['ok' => false, 'token' => null, 'error' => "File not found: {$filePath}"];
        }

        // Шаг 1: Запрос URL для загрузки
        $initRes = $this->request('POST', '/uploads', ['type' => $type]);
        if (!$initRes['ok'] || empty($initRes['data']['url'])) {
            return [
                'ok'    => false,
                'token' => null,
                'error' => 'Failed to get upload URL: ' . ($initRes['error'] ?? 'unknown'),
            ];
        }

        $uploadUrl   = $initRes['data']['url'];
        $uploadToken = $initRes['data']['token'] ?? null;

        // Шаг 2: Отправка файла через multipart/form-data
        $cfile = new CURLFile(realpath($filePath), mime_content_type($filePath) ?: 'application/octet-stream', basename($filePath));
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $uploadUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: ' . $this->token,
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, ['data' => $cfile]);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 120);

        $uploadRaw = curl_exec($ch);
        $httpCode  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr   = curl_error($ch);
        curl_close($ch);

        if ($uploadRaw === false || $httpCode < 200 || $httpCode >= 300) {
            $errMsg = $curlErr ?: "Upload HTTP {$httpCode}: {$uploadRaw}";
            $this->logError("Upload file failed: {$errMsg}");
            return ['ok' => false, 'token' => null, 'error' => $errMsg];
        }

        $uploadRes = json_decode($uploadRaw, true);
        $finalToken = $uploadRes['token'] ?? $uploadToken;
        if (empty($finalToken) && !empty($uploadRes['photos']) && is_array($uploadRes['photos'])) {
            $firstPhoto = reset($uploadRes['photos']);
            if (is_array($firstPhoto) && !empty($firstPhoto['token'])) {
                $finalToken = $firstPhoto['token'];
            }
        }

        if (empty($finalToken)) {
            $errMsg = 'Token not found in upload response: ' . substr((string)$uploadRaw, 0, 300);
            $this->logError($errMsg);
            return ['ok' => false, 'token' => null, 'error' => $errMsg];
        }

        return [
            'ok'    => true,
            'token' => $finalToken,
            'error' => null,
        ];
    }

    /**
     * Закрепление сообщения в чате/канале (PUT /chats/{chatId}/pin)
     *
     * @param string|int $chatId Идентификатор чата или канала
     * @param string $messageId Идентификатор сообщения (mid)
     * @return array
     */
    public function pinMessage(string|int $chatId, string $messageId): array {
        return $this->request('PUT', "/chats/{$chatId}/pin", [], [
            'message_id' => (string)$messageId,
        ]);
    }

    /**
     * Снятие закрепления сообщения в чате/канале (DELETE /chats/{chatId}/pin)
     *
     * @param string|int $chatId Идентификатор чата или канала
     * @return array
     */
    public function unpinMessage(string|int $chatId): array {
        return $this->request('DELETE', "/chats/{$chatId}/pin");
    }

    /**
     * Скачивание бинарного содержимого файла по URL (с поддержкой авторизации MAX API)
     *
     * @param string $url URL файла
     * @param int $timeout Таймаут скачивания в секундах
     * @return string|null Бинарные данные файла или null в случае ошибки
     */
    public function downloadFileBinary(string $url, int $timeout = 15): ?string {
        if (empty($url)) {
            return null;
        }

        // Если это локальный путь к файлу
        if (file_exists($url)) {
            $content = @file_get_contents($url);
            return $content !== false ? $content : null;
        }

        $headers = [];
        if (!empty($this->token) && (str_contains($url, 'max.ru') || str_starts_with($url, '/'))) {
            $headers[] = 'Authorization: ' . $this->token;
        }

        $sslVerify = defined('MAX_SSL_VERIFY') ? (bool)MAX_SSL_VERIFY : (PHP_OS_FAMILY !== 'Windows');

        if (!function_exists('curl_init')) {
            $headerStr = !empty($headers) ? implode("\r\n", $headers) . "\r\n" : '';
            $context = stream_context_create([
                'http' => [
                    'method'        => 'GET',
                    'header'        => $headerStr,
                    'timeout'       => $timeout,
                    'follow_location' => 1,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => $sslVerify,
                    'verify_peer_name' => $sslVerify,
                ],
            ]);
            $data = @file_get_contents($url, false, $context);
            return $data !== false ? $data : null;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 7);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);

        $sslVerify = defined('MAX_SSL_VERIFY') ? (bool)MAX_SSL_VERIFY : (PHP_OS_FAMILY !== 'Windows');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);

        $headers = [];
        // Если запрос идет к облаку MAX API, добавляем заголовок авторизации
        if (!empty($this->token) && (str_contains($url, 'max.ru') || str_starts_with($url, '/'))) {
            $headers[] = 'Authorization: ' . $this->token;
        }
        if (!empty($headers)) {
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        }

        $data = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($data === false || $httpCode < 200 || $httpCode >= 300) {
            $this->logError("Download file failed (HTTP {$httpCode}, cURL: {$curlErr}) for URL: {$url}");
            return null;
        }

        return $data;
    }

    /**
     * Установка команд бота (PATCH /me/commands)
     */
    public function setMyCommands(array $commands): array {
        return $this->request('PATCH', '/me/commands', [], ['commands' => $commands]);
    }

    /**
     * Логирование ошибок API
     */
    private function logError(string $message): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'api_errors.log';
        $time = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[{$time}] {$message}\n", FILE_APPEND);
    }
}
