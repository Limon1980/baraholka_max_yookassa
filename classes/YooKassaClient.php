<?php
/**
 * classes/YooKassaClient.php — Клиент API ЮKassa (версия v3)
 * Создание платежей (СБП/карты, 54-ФЗ чек) и прямая верификация статуса
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

class YooKassaClient {
    private string $shopId;
    private string $secretKey;
    private string $apiUrl;
    private int $connectTimeout;
    private int $timeout;
    private bool $testMode;
    private string $lastError = '';
    private static ?\Closure $globalMockExecutor = null;

    public static function setGlobalMockExecutor(?callable $executor): void {
        self::$globalMockExecutor = $executor ? \Closure::fromCallable($executor) : null;
    }

    public function __construct(
        ?string $shopId = null,
        ?string $secretKey = null,
        int $connectTimeout = 7,
        int $timeout = 20,
        ?bool $testMode = null
    ) {
        $this->testMode = $testMode ?? (defined('YOOKASSA_TEST_MODE') && YOOKASSA_TEST_MODE);

        if ($this->testMode) {
            $defaultShopId = defined('YOOKASSA_TEST_SHOP_ID') ? (string)YOOKASSA_TEST_SHOP_ID : (defined('YOOKASSA_SHOP_ID') ? (string)YOOKASSA_SHOP_ID : '');
            $defaultSecret = defined('YOOKASSA_TEST_SECRET_KEY') ? (string)YOOKASSA_TEST_SECRET_KEY : (defined('YOOKASSA_SECRET_KEY') ? (string)YOOKASSA_SECRET_KEY : '');
        } else {
            $defaultShopId = defined('YOOKASSA_SHOP_ID') ? (string)YOOKASSA_SHOP_ID : '';
            $defaultSecret = defined('YOOKASSA_SECRET_KEY') ? (string)YOOKASSA_SECRET_KEY : '';
        }

        $this->shopId         = $shopId ?? $defaultShopId;
        $this->secretKey      = $secretKey ?? $defaultSecret;
        $this->apiUrl         = 'https://api.yookassa.ru/v3/payments';
        $this->connectTimeout = $connectTimeout;
        $this->timeout        = $timeout;
    }

    /**
     * Текст последней ошибки
     */
    public function getLastError(): string {
        return $this->lastError;
    }

    /**
     * Флаг тестового режима магазина
     */
    public function isTestMode(): bool {
        return $this->testMode;
    }

    /**
     * Идентификатор магазина
     */
    public function getShopId(): string {
        return $this->shopId;
    }

    /**
     * Проверка, настроены ли реквизиты магазина ЮKassa
     */
    public function isConfigured(): bool {
        if (empty($this->shopId) || empty($this->secretKey)) {
            return false;
        }
        if (str_starts_with($this->shopId, 'YOUR_') || str_starts_with($this->secretKey, 'YOUR_')) {
            return false;
        }
        return true;
    }

    /**
     * Создание платежа в ЮKassa
     *
     * @param int $adId ID объявления
     * @param string $chatId ID пользователя в MAX
     * @param float $amount Сумма платежа в рублях
     * @param string $description Описание платежа
     * @param string|null $customerEmail Email для отправки чека 54-ФЗ
     * @param string|null $idempotenceKey Уникальный ключ идемпотентности
     * @param array|null $extraMetadata Дополнительные метаданные (pay_type, hours)
     * @param bool $forceSbp Принудительно ограничить метод только СБП (sbp)
     * @return array|null ['payment_id' => string, 'confirmation_url' => string, 'raw' => array]
     */
    public function createPayment(
        int $adId,
        string $chatId,
        float $amount,
        string $description,
        ?string $customerEmail = null,
        ?string $idempotenceKey = null,
        ?array $extraMetadata = null,
        bool $forceSbp = false
    ): ?array {
        $key = $idempotenceKey ?: $this->generateIdempotenceKey($adId);
        $rawReturnUrl = defined('YOOKASSA_RETURN_URL') ? YOOKASSA_RETURN_URL : 'https://max.ru';
        $returnUrl = (!empty($rawReturnUrl) && $rawReturnUrl !== '-') ? $rawReturnUrl : 'https://max.ru';
        $receiptEmail = $customerEmail ?: (defined('YOOKASSA_RECEIPT_EMAIL') ? YOOKASSA_RECEIPT_EMAIL : 'receipt@example.com');

        $metadata = [
            'ad_id'   => (string)$adId,
            'chat_id' => (string)$chatId,
        ];
        if (!empty($extraMetadata)) {
            $metadata = array_merge($metadata, $extraMetadata);
        }

        $payload = [
            'amount' => [
                'value'    => number_format($amount, 2, '.', ''),
                'currency' => 'RUB',
            ],
            'capture' => true,
            'confirmation' => [
                'type'       => 'redirect',
                'return_url' => $returnUrl,
            ],
            'description' => mb_substr($description, 0, 128),
            'metadata' => $metadata,
            'receipt' => [
                'customer' => [
                    'email' => $receiptEmail,
                ],
                'items' => [
                    [
                        'description'     => mb_substr($description, 0, 128),
                        'quantity'        => '1.00',
                        'amount'          => [
                            'value'    => number_format($amount, 2, '.', ''),
                            'currency' => 'RUB',
                        ],
                        'vat_code'        => 1,
                        'payment_mode'    => 'full_payment',
                        'payment_subject' => 'service',
                    ],
                ],
            ],
        ];

        // Ограничение способа оплаты только СБП (sbp) допустимо только в боевом магазине
        $useSbp = !$this->testMode && ($forceSbp || (defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true));
        if ($useSbp) {
            $payload['payment_method_data'] = [
                'type' => 'sbp',
            ];
        }

        $headers = [
            'Content-Type: application/json',
            'Idempotence-Key: ' . $key,
        ];

        if (self::$globalMockExecutor !== null) {
            [$response, $curlErrno, $curlError, $httpCode] = (self::$globalMockExecutor)($this->apiUrl, $payload, $headers);
        } else {
            $ch = curl_init($this->apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERPWD        => "{$this->shopId}:{$this->secretKey}",
                CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
                CURLOPT_TIMEOUT        => $this->timeout,
                CURLOPT_SSL_VERIFYPEER => true,
            ]);

            $response   = curl_exec($ch);
            $curlErrno  = curl_errno($ch);
            $curlError  = curl_error($ch);
            $httpCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }

        if ($curlErrno !== 0) {
            $this->lastError = "cURL error ({$curlErrno}): {$curlError}";
            $this->log('curl_error', ['errno' => $curlErrno, 'error' => $curlError, 'ad_id' => $adId]);
            return null;
        }

        $decoded = json_decode((string)$response, true);
        if ($httpCode !== 200 && $httpCode !== 201) {
            $errDetail = isset($decoded['description']) ? $decoded['description'] : (is_string($response) ? $response : 'HTTP ' . $httpCode);
            $this->lastError = "HTTP {$httpCode}: {$errDetail}";
            $this->log('create_payment_error', [
                'http_code' => $httpCode,
                'response'  => $decoded ?? $response,
                'ad_id'     => $adId,
            ]);
            return null;
        }

        $paymentId = $decoded['id'] ?? null;
        $confirmationUrl = $decoded['confirmation']['confirmation_url'] ?? null;

        if (!$paymentId || !$confirmationUrl) {
            $this->lastError = 'Invalid response format: missing payment_id or confirmation_url';
            $this->log('invalid_response_format', ['response' => $decoded]);
            return null;
        }

        return [
            'payment_id'       => $paymentId,
            'confirmation_url' => $confirmationUrl,
            'raw'              => $decoded,
        ];
    }

    /**
     * Прямая верификация статуса платежа через GET запрос к ЮKassa
     *
     * @param string $paymentId ID платежа в ЮKassa
     * @return array|null Полный объект платежа или null при ошибке
     */
    public function verifyPayment(string $paymentId): ?array {
        $paymentIdClean = trim($paymentId);
        if ($paymentIdClean === '') {
            return null;
        }

        $url = $this->apiUrl . '/' . urlencode($paymentIdClean);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => "{$this->shopId}:{$this->secretKey}",
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);

        $response   = curl_exec($ch);
        $curlErrno  = curl_errno($ch);
        $curlError  = curl_error($ch);
        $httpCode   = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($curlErrno !== 0) {
            $this->log('verify_curl_error', ['errno' => $curlErrno, 'error' => $curlError, 'payment_id' => $paymentIdClean]);
            return null;
        }

        $decoded = json_decode((string)$response, true);
        if ($httpCode !== 200 || !is_array($decoded)) {
            $this->log('verify_http_error', [
                'http_code'  => $httpCode,
                'payment_id' => $paymentIdClean,
                'response'   => $decoded ?? $response,
            ]);
            return null;
        }

        return $decoded;
    }

    /**
     * Формирование структуры полезной нагрузки платежа для тестирования и инспекции
     */
    public function buildPaymentPayload(
        int $adId,
        string $chatId,
        float $amount,
        string $description,
        ?string $customerEmail = null
    ): array {
        $returnUrl = defined('YOOKASSA_RETURN_URL') ? YOOKASSA_RETURN_URL : 'https://max.ru';
        $receiptEmail = $customerEmail ?: (defined('YOOKASSA_RECEIPT_EMAIL') ? YOOKASSA_RECEIPT_EMAIL : 'receipt@example.com');

        $payload = [
            'amount' => [
                'value'    => number_format($amount, 2, '.', ''),
                'currency' => 'RUB',
            ],
            'capture' => true,
            'confirmation' => [
                'type'       => 'redirect',
                'return_url' => $returnUrl,
            ],
            'description' => mb_substr($description, 0, 128),
            'metadata' => [
                'ad_id'   => (string)$adId,
                'chat_id' => (string)$chatId,
            ],
            'receipt' => [
                'customer' => [
                    'email' => $receiptEmail,
                ],
                'items' => [
                    [
                        'description'     => mb_substr($description, 0, 128),
                        'quantity'        => '1.00',
                        'amount'          => [
                            'value'    => number_format($amount, 2, '.', ''),
                            'currency' => 'RUB',
                        ],
                        'vat_code'        => 1,
                        'payment_mode'    => 'full_payment',
                        'payment_subject' => 'service',
                    ],
                ],
            ],
        ];

        if (!$this->testMode && defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true) {
            $payload['payment_method_data'] = [
                'type' => 'sbp',
            ];
        }

        return $payload;
    }

    /**
     * Генерация уникального Idempotence-Key
     */
    private function generateIdempotenceKey(int $adId): string {
        try {
            return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
                mt_rand(0, 0xffff), mt_rand(0, 0xffff),
                mt_rand(0, 0xffff),
                mt_rand(0, 0x0fff) | 0x4000,
                mt_rand(0, 0x3fff) | 0x8000,
                mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
            );
        } catch (\Throwable $e) {
            return md5("ad_{$adId}_" . microtime(true) . '_' . mt_rand(1000, 9999));
        }
    }

    /**
     * Логирование событий ЮKassa в logs/yookassa.log
     */
    private function log(string $event, array $data = []): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'yookassa.log';
        $entry = [
            'ts'    => date('Y-m-d H:i:s'),
            'event' => $event,
            'data'  => $data,
        ];
        @file_put_contents($logFile, json_encode($entry, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
    }
}
