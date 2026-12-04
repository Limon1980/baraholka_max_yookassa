<?php
/**
 * classes/YooKassaMcpClient.php — Клиент JSON-RPC 2.0 к MCP-серверу ЮKassa (Model Context Protocol)
 * Спецификация: https://mcp.yookassa.ru
 * Реализует tools/list с кэшированием (24 часа), tools/call и конвертацию в формат OpenRouter.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

class YooKassaMcpClient {
    private string $mcpUrl;
    private string $mcpToken;
    private int $cacheTtl;
    private int $timeout;
    private string $cacheFile;
    private ?\Closure $mockExecutor = null;
    private ?YooKassaClient $yooKassaClient = null;
    private array $lastRequestStats = [];
    private array $lastDiscoveryInfo = [
        'source'            => 'default_schema',
        'cache_age_seconds' => 0,
        'tools_count'       => 0,
    ];

    public function __construct(
        ?string $mcpUrl = null,
        ?string $mcpToken = null,
        ?int $cacheTtl = null,
        int $timeout = 15
    ) {
        $this->mcpUrl   = rtrim($mcpUrl ?? (defined('YOOKASSA_MCP_URL') ? YOOKASSA_MCP_URL : 'https://mcp.yookassa.ru'), '/');
        $this->mcpToken = trim($mcpToken ?? (defined('YOOKASSA_MCP_TOKEN') ? YOOKASSA_MCP_TOKEN : ''));
        $this->cacheTtl = $cacheTtl ?? (defined('YOOKASSA_MCP_CACHE_TTL') ? (int)YOOKASSA_MCP_CACHE_TTL : 86400);
        $this->timeout  = $timeout;

        $botDir = defined('BOT_DIR') ? BOT_DIR : __DIR__ . '/../';
        $this->cacheFile = $botDir . 'cache/yookassa_mcp_tools.json';
    }

    /**
     * Установка мок-обработчика для юнит-тестирования
     */
    public function setMockExecutor(?\Closure $executor): void {
        $this->mockExecutor = $executor;
    }

    /**
     * Установка клиента YooKassaClient (для юнит-тестирования и DI)
     */
    public function setYooKassaClient(?YooKassaClient $client): void {
        $this->yooKassaClient = $client;
    }

    /**
     * Получить статистику последнего JSON-RPC запроса
     */
    public function getLastRequestStats(): array {
        return $this->lastRequestStats;
    }

    /**
     * Получить метаданные последнего обнаружения схемы инструментов (getTools)
     */
    public function getLastDiscoveryInfo(): array {
        return $this->lastDiscoveryInfo;
    }

    /**
     * Базовый транспорт отправки JSON-RPC 2.0 запросов
     */
    public function sendJsonRpc(string $method, array $params = [], int $id = 1): array {
        $startTs = microtime(true);

        if ($this->mockExecutor !== null) {
            $mockRes = ($this->mockExecutor)($method, $params, $id);
            $durationMs = (int)round((microtime(true) - $startTs) * 1000);
            $this->lastRequestStats = [
                'method'      => $method,
                'http_code'   => (int)($mockRes['code'] ?? 200),
                'duration_ms' => $durationMs,
                'endpoint'    => $this->mcpUrl,
                'ok'          => !empty($mockRes['ok']),
            ];
            return $mockRes;
        }

        $payload = [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => $method,
            'params'  => empty($params) ? new \stdClass() : $params,
        ];

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
        ];

        if (!empty($this->mcpToken) && $this->mcpToken !== 'YOUR_YOOKASSA_MCP_TOKEN') {
            $headers[] = 'Authorization: Bearer ' . $this->mcpToken;
        }

        $sslVerify = defined('MAX_SSL_VERIFY') ? (bool)MAX_SSL_VERIFY : (PHP_OS_FAMILY !== 'Windows');

        // Если модуль cURL не включен, используем stream_context (fallback)
        if (!function_exists('curl_init')) {
            $context = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers) . "\r\n",
                    'content'       => $jsonPayload,
                    'timeout'       => $this->timeout,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => $sslVerify,
                    'verify_peer_name' => $sslVerify,
                ],
            ]);

            $rawResponse = @file_get_contents($this->mcpUrl, false, $context);
            $httpCode = 0;
            if (isset($http_response_header) && is_array($http_response_header)) {
                if (preg_match('/HTTP\/\S+\s+(\d+)/', $http_response_header[0] ?? '', $m)) {
                    $httpCode = (int)$m[1];
                }
            }

            if ($rawResponse === false) {
                $errText = "Stream transport failed for URL: {$this->mcpUrl}";
                $this->logError("sendJsonRpc stream failed: {$errText}");
                $this->recordRequestStats($method, $httpCode, $startTs, false);
                return [
                    'ok'     => false,
                    'code'   => $httpCode,
                    'result' => null,
                    'error'  => $errText,
                ];
            }

            $decoded = json_decode((string)$rawResponse, true);
            if (!is_array($decoded)) {
                $cleanRaw = trim(strip_tags((string)$rawResponse));
                $errDetail = $cleanRaw !== '' ? mb_substr($cleanRaw, 0, 250) : 'пустой ответ';
                $errText = "Некорректный ответ ЮKassa (HTTP {$httpCode}): {$errDetail}";
                $this->logError("sendJsonRpc stream invalid JSON: {$errText}");
                $this->recordRequestStats($method, $httpCode, $startTs, false);
                return [
                    'ok'     => false,
                    'code'   => $httpCode,
                    'result' => null,
                    'error'  => $errText,
                ];
            }

            // Обработка ошибок JSON-RPC или нативных REST-ошибок ЮKassa (type: error, description)
            if (isset($decoded['error']) || (isset($decoded['type']) && $decoded['type'] === 'error') || $httpCode >= 400) {
                $rpcErr = $decoded['description'] ?? null;
                if (!$rpcErr && isset($decoded['error'])) {
                    $rpcErr = is_array($decoded['error']) ? ($decoded['error']['message'] ?? json_encode($decoded['error'], JSON_UNESCAPED_UNICODE)) : (string)$decoded['error'];
                }
                if (!$rpcErr) {
                    $rpcErr = "HTTP {$httpCode}: " . json_encode($decoded, JSON_UNESCAPED_UNICODE);
                }
                $this->recordRequestStats($method, $httpCode, $startTs, false);
                return [
                    'ok'     => false,
                    'code'   => $httpCode,
                    'result' => null,
                    'error'  => $rpcErr,
                ];
            }

            $this->recordRequestStats($method, $httpCode, $startTs, true);
            return [
                'ok'     => true,
                'code'   => $httpCode,
                'result' => $decoded['result'] ?? null,
                'error'  => null,
            ];
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $this->mcpUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_ENCODING, ''); // Автоматическая распаковка gzip, deflate, br
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 7);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);

        // Сервер ЮKassa в РФ — отключаем прокси
        curl_setopt($ch, CURLOPT_PROXY, '');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $sslVerify);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $sslVerify ? 2 : 0);

        $rawResponse = curl_exec($ch);
        $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError   = curl_error($ch);
        $curlErrno   = curl_errno($ch);
        curl_close($ch);

        if ($rawResponse === false || $curlErrno !== 0) {
            $errText = "cURL error ({$curlErrno}): {$curlError}";
            $this->logError("sendJsonRpc failed: {$errText} | Method: {$method}");
            $this->recordRequestStats($method, $httpCode, $startTs, false);
            return [
                'ok'     => false,
                'code'   => $httpCode,
                'result' => null,
                'error'  => $errText,
            ];
        }

        $decoded = json_decode((string)$rawResponse, true);
        if (!is_array($decoded)) {
            $cleanRaw = trim(strip_tags((string)$rawResponse));
            $errDetail = $cleanRaw !== '' ? mb_substr($cleanRaw, 0, 250) : 'пустой ответ';
            $errText = "Некорректный ответ ЮKassa (HTTP {$httpCode}): {$errDetail}";
            $this->logError("sendJsonRpc invalid JSON: {$errText}");
            $this->recordRequestStats($method, $httpCode, $startTs, false);
            return [
                'ok'     => false,
                'code'   => $httpCode,
                'result' => null,
                'error'  => $errText,
            ];
        }

        // Обработка ошибок JSON-RPC или нативных REST-ошибок ЮKassa (type: error, description)
        if (isset($decoded['error']) || (isset($decoded['type']) && $decoded['type'] === 'error') || $httpCode >= 400) {
            $rpcErr = $decoded['description'] ?? null;
            if (!$rpcErr && isset($decoded['error'])) {
                $rpcErr = is_array($decoded['error']) ? ($decoded['error']['message'] ?? json_encode($decoded['error'], JSON_UNESCAPED_UNICODE)) : (string)$decoded['error'];
            }
            if (!$rpcErr) {
                $rpcErr = "HTTP {$httpCode}: " . json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
            $this->logError("sendJsonRpc RPC error: {$rpcErr} | Method: {$method}");
            $this->recordRequestStats($method, $httpCode, $startTs, false);
            return [
                'ok'     => false,
                'code'   => $httpCode,
                'result' => null,
                'error'  => $rpcErr,
            ];
        }

        $this->recordRequestStats($method, $httpCode, $startTs, true);
        return [
            'ok'     => true,
            'code'   => $httpCode,
            'result' => $decoded['result'] ?? null,
            'error'  => null,
        ];
    }

    private function recordRequestStats(string $method, int $httpCode, float $startTs, bool $ok): void {
        $this->lastRequestStats = [
            'method'      => $method,
            'http_code'   => $httpCode,
            'duration_ms' => (int)round((microtime(true) - $startTs) * 1000),
            'endpoint'    => $this->mcpUrl,
            'ok'          => $ok,
        ];
    }

    /**
     * Получение схемы инструментов ЮKassa MCP с кэшированием (24 часа)
     *
     * @param bool $forceRefresh Принудительное обновление кэша
     * @return array Массив инструментов
     */
    public function getTools(bool $forceRefresh = false): array {
        $cacheDir = dirname($this->cacheFile);
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0777, true);
        }

        // Проверка локального кэша
        if (!$forceRefresh && file_exists($this->cacheFile) && filesize($this->cacheFile) > 0) {
            $mtime = filemtime($this->cacheFile);
            if ($mtime && (time() - $mtime) < $this->cacheTtl) {
                $cached = @file_get_contents($this->cacheFile);
                $decoded = json_decode((string)$cached, true);
                if (is_array($decoded) && !empty($decoded)) {
                    $this->lastDiscoveryInfo = [
                        'source'            => 'cache',
                        'cache_age_seconds' => max(0, time() - $mtime),
                        'tools_count'       => count($decoded),
                    ];
                    return $decoded;
                }
            }
        }

        // Запрос к MCP-серверу
        $response = $this->sendJsonRpc('tools/list', [], 1);
        if ($response['ok'] && is_array($response['result'])) {
            $tools = $response['result']['tools'] ?? $response['result'];
            if (is_array($tools) && !empty($tools)) {
                @file_put_contents($this->cacheFile, json_encode($tools, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                $this->lastDiscoveryInfo = [
                    'source'            => 'live_rpc',
                    'cache_age_seconds' => 0,
                    'tools_count'       => count($tools),
                ];
                return $tools;
            }
        }

        // Fallback 1: если есть устаревший кэш
        if (file_exists($this->cacheFile) && filesize($this->cacheFile) > 0) {
            $mtime = (int)@filemtime($this->cacheFile);
            $cached = @file_get_contents($this->cacheFile);
            $decoded = json_decode((string)$cached, true);
            if (is_array($decoded) && !empty($decoded)) {
                $this->lastDiscoveryInfo = [
                    'source'            => 'cache',
                    'cache_age_seconds' => $mtime > 0 ? max(0, time() - $mtime) : 0,
                    'tools_count'       => count($decoded),
                ];
                return $decoded;
            }
        }

        // Fallback 2: встроенная схема ЮKassa MCP (отказоустойчивость при первом старте без сети)
        $defaultTools = $this->getDefaultToolsSchema();
        @file_put_contents($this->cacheFile, json_encode($defaultTools, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->lastDiscoveryInfo = [
            'source'            => 'default_schema',
            'cache_age_seconds' => 0,
            'tools_count'       => count($defaultTools),
        ];
        return $defaultTools;
    }

    /**
     * Конвертация схемы инструментов MCP в формат инструментов OpenAI / OpenRouter
     * 
     * @param array|null $onlyTools Фильтр по именам инструментов (по умолчанию ['create_payment', 'get_payment'])
     * @return array
     */
    public function getOpenRouterTools(?array $onlyTools = ['create_payment', 'get_payment']): array {
        $mcpTools = $this->getTools();
        $openRouterTools = [];

        foreach ($mcpTools as $tool) {
            $name = $tool['name'] ?? '';
            if (empty($name)) {
                continue;
            }

            if (!empty($onlyTools) && !in_array($name, $onlyTools, true)) {
                continue;
            }

            $parameters = $tool['inputSchema'] ?? new \stdClass();

            $openRouterTools[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $name,
                    'description' => $tool['description'] ?? '',
                    'parameters'  => $parameters,
                ],
            ];
        }

        return $openRouterTools;
    }

    /**
     * Вызов инструмента через MCP (tools/call)
     *
     * @param string $toolName Имя инструмента (например, create_payment)
     * @param array $arguments Аргументы инструмента
     * @return array ['success' => bool, 'data' => ?array, 'error' => ?string]
     */
    public function callTool(string $toolName, array $arguments): array {
        // Нормализация аргументов для create_payment под официальный формат ЮKassa
        if ($toolName === 'create_payment') {
            if (isset($arguments['amount'])) {
                if (is_numeric($arguments['amount'])) {
                    $arguments['amount'] = [
                        'value'    => number_format((float)$arguments['amount'], 2, '.', ''),
                        'currency' => 'RUB',
                    ];
                } elseif (is_array($arguments['amount']) && isset($arguments['amount']['value'])) {
                    $arguments['amount']['value'] = number_format((float)$arguments['amount']['value'], 2, '.', '');
                    if (empty($arguments['amount']['currency'])) {
                        $arguments['amount']['currency'] = 'RUB';
                    }
                }
            }
            if (!empty($arguments['description'])) {
                $arguments['description'] = mb_substr((string)$arguments['description'], 0, 128);
            }

            // Ограничение способа оплаты только СБП включается только при YOOKASSA_FORCE_SBP === true и выключенном тестовом режиме
            if ($this->shouldForceSbp()) {
                $arguments['payment_method_data'] = [
                    'type' => 'sbp',
                ];
            } else {
                unset($arguments['payment_method_data']);
            }
        } elseif ($toolName === 'get_payment') {
            if (isset($arguments['payment_id']) && !isset($arguments['id'])) {
                $arguments['id'] = (string)$arguments['payment_id'];
                unset($arguments['payment_id']);
            }
        }

        $params = [
            'name'      => $toolName,
            'arguments' => $arguments,
        ];

        $res = $this->sendJsonRpc('tools/call', $params, 2);

        if (!$res['ok']) {
            return [
                'success' => false,
                'data'    => null,
                'error'   => $res['error'] ?? 'MCP tools/call request failed',
            ];
        }

        $result = $res['result'] ?? [];

        // Проверка флага ошибки в ответе MCP
        if (!empty($result['isError'])) {
            $errContent = '';
            if (isset($result['content']) && is_array($result['content'])) {
                foreach ($result['content'] as $c) {
                    if (isset($c['text'])) {
                        $errContent .= $c['text'] . ' ';
                    }
                }
            }
            $errMsg = trim($errContent) ?: 'MCP tool reported error';
            $this->logError("callTool '{$toolName}' error: {$errMsg}");
            return [
                'success' => false,
                'data'    => $result,
                'error'   => $errMsg,
            ];
        }

        // Парсинг структурированных данных из result.content
        $parsedData = $this->extractDataFromMcpContent($result);

        return [
            'success' => true,
            'data'    => $parsedData,
            'error'   => null,
        ];
    }

    /**
     * Проверяет, нужно ли принудительно ограничивать оплату только СБП
     */
    private function shouldForceSbp(): bool {
        if (defined('YOOKASSA_TEST_MODE') && YOOKASSA_TEST_MODE === true) {
            return false;
        }
        return defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true;
    }

    /**
     * Создание платежа через инструмент MCP create_payment
     *
     * @param float $amount Сумма в рублях
     * @param string $description Назначение платежа
     * @param array|null $metadata Дополнительные метаданные
     * @return array|null ['payment_id' => ..., 'confirmation_url' => ..., 'raw' => ...]
     */
    public function createPayment(float $amount, string $description, ?array $metadata = null): ?array {
        $args = [
            'amount'      => round($amount, 2),
            'description' => $description,
        ];
        if ($this->shouldForceSbp()) {
            $args['payment_method_data'] = [
                'type' => 'sbp',
            ];
        }
        if (!empty($metadata)) {
            $args['metadata'] = $metadata;
        }

        // Если задан mock-обработчик (для юнит-тестов) — вызываем callTool напрямую без реальных HTTP-запросов
        if ($this->mockExecutor !== null) {
            $res = $this->callTool('create_payment', $args);
            if (!$res['success'] || empty($res['data'])) {
                return null;
            }
            $data = $res['data'];
            $paymentId = $data['id'] ?? $data['payment_id'] ?? null;
            $confirmUrl = $data['confirmation_url'] ?? $data['confirmation']['confirmation_url'] ?? null;
            if (empty($paymentId) || empty($confirmUrl)) {
                return null;
            }
            return [
                'payment_id'       => (string)$paymentId,
                'confirmation_url' => (string)$confirmUrl,
                'raw'              => $data,
            ];
        }

        $transport = defined('PIN_PAYMENT_TRANSPORT') ? (string)PIN_PAYMENT_TRANSPORT : 'mcp';

        // Опциональный режим строгого REST-шлюза СБП
        if ($transport === 'rest_sbp') {
            require_once __DIR__ . '/YooKassaClient.php';
            $yooClient = $this->yooKassaClient ?? new YooKassaClient();
            if ($yooClient->isConfigured()) {
                $adId = (int)($metadata['ad_id'] ?? 0);
                $chatId = (string)($metadata['chat_id'] ?? '');
                $sbpRes = $yooClient->createPayment($adId, $chatId, $amount, $description, null, null, $metadata, $this->shouldForceSbp());
                if ($sbpRes && !empty($sbpRes['payment_id']) && !empty($sbpRes['confirmation_url'])) {
                    return $sbpRes;
                }
            }
        }

        // Основной транспорт по умолчанию: нативное создание платежа через ЮKassa MCP tools/call
        $res = $this->callTool('create_payment', $args);
        if ($res['success'] && !empty($res['data'])) {
            $data = $res['data'];
            $paymentId = $data['id'] ?? $data['payment_id'] ?? null;
            $confirmUrl = $data['confirmation_url'] ?? $data['confirmation']['confirmation_url'] ?? null;

            if (!empty($paymentId) && !empty($confirmUrl)) {
                return [
                    'payment_id'       => (string)$paymentId,
                    'confirmation_url' => (string)$confirmUrl,
                    'raw'              => $data,
                ];
            }
        }

        $this->logError("createPayment MCP tool call failed: " . ($res['error'] ?? 'empty data'));

        // Аварийный fallback на REST API YooKassaClient при сбое MCP (если настроен)
        if ($transport !== 'rest_sbp') {
            require_once __DIR__ . '/YooKassaClient.php';
            $yooClient = $this->yooKassaClient ?? new YooKassaClient();
            if ($yooClient->isConfigured()) {
                $adId = (int)($metadata['ad_id'] ?? 0);
                $chatId = (string)($metadata['chat_id'] ?? '');
                $sbpRes = $yooClient->createPayment($adId, $chatId, $amount, $description, null, null, $metadata, $this->shouldForceSbp());
                if ($sbpRes && !empty($sbpRes['payment_id']) && !empty($sbpRes['confirmation_url'])) {
                    return $sbpRes;
                }
            }
        }

        return null;
    }

    /**
     * Получение информации о платеже через инструмент MCP get_payment
     * с автоматическим отказоустойчивым Fallback на официальный REST API ЮKassa
     *
     * @param string $paymentId Идентификатор платежа ЮKassa
     * @return array|null Нормализованный массив данных платежа (содержит ключ 'status')
     */
    public function getPayment(string $paymentId): ?array {
        $paymentIdClean = trim($paymentId);
        if ($paymentIdClean === '') {
            return null;
        }

        // 1. Попытка получить статус через MCP-инструмент get_payment
        $res = $this->callTool('get_payment', ['id' => $paymentIdClean]);
        if ($res['success'] && !empty($res['data'])) {
            $data = $res['data'];
            // Если в ответе есть статус — возвращаем данные MCP
            if (!empty($data['status'])) {
                return $data;
            }
        }

        // 2. Fallback: прямой опрос официального REST API ЮKassa (v3/payments/{id})
        if ($this->mockExecutor !== null && $this->yooKassaClient === null) {
            return null;
        }
        require_once __DIR__ . '/YooKassaClient.php';
        $yooClient = $this->yooKassaClient ?? new YooKassaClient();
        if ($yooClient->isConfigured()) {
            $verified = $yooClient->verifyPayment($paymentIdClean);
            if ($verified && !empty($verified['status'])) {
                return $verified;
            }
        }

        $this->logError("getPayment: не удалось получить данные платежа {$paymentIdClean} ни через MCP, ни через REST API ЮKassa");
        return null;
    }

    /**
     * Извлечение ассоциативного массива из content ответа MCP
     */
    private function extractDataFromMcpContent(array $mcpResult): array {
        // Если result уже содержит поля платежа напрямую
        if (isset($mcpResult['id']) || isset($mcpResult['payment_id'])) {
            return $mcpResult;
        }

        // Если данные завернуты в content: [{'type': 'text', 'text': '...'}]
        if (isset($mcpResult['content']) && is_array($mcpResult['content'])) {
            foreach ($mcpResult['content'] as $block) {
                if (($block['type'] ?? '') === 'text' && !empty($block['text'])) {
                    $text = trim((string)$block['text']);
                    $decoded = json_decode($text, true);
                    if (is_array($decoded)) {
                        return $decoded;
                    }
                    // Попытка извлечь JSON из markdown блока
                    if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $text, $matches)) {
                        $mdDecoded = json_decode($matches[1], true);
                        if (is_array($mdDecoded)) {
                            return $mdDecoded;
                        }
                    }
                }
            }
        }

        return $mcpResult;
    }

    /**
     * Эталонная резервная схема инструментов ЮKassa MCP
     */
    public function getDefaultToolsSchema(): array {
        return [
            [
                'name'        => 'create_payment',
                'description' => 'Создание платежа в ЮKassa и получение ссылки для оплаты клиентом',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'amount' => [
                            'description' => 'Сумма платежа в российских рублях (число или объект {value: "100.00", currency: "RUB"})',
                        ],
                        'description' => [
                            'type'        => 'string',
                            'description' => 'Назначение платежа (описание услуги)',
                        ],
                        'payment_method_data' => [
                            'type'        => 'object',
                            'description' => 'Опциональный способ оплаты (например, {"type": "sbp"} для СБП; не передавай, чтобы были доступны банковские карты и другие способы)',
                        ],
                        'metadata' => [
                            'type'        => 'object',
                            'description' => 'Дополнительные метаданные заказа (ad_id, hours, chat_id)',
                        ],
                    ],
                    'required' => ['amount', 'description'],
                ],
            ],
            [
                'name'        => 'get_payment',
                'description' => 'Возвращает данные платежа по его идентификатору id',
                'inputSchema' => [
                    'type'       => 'object',
                    'properties' => [
                        'id' => [
                            'type'        => 'string',
                            'description' => 'Уникальный идентификатор платежа в системе ЮKassa (36 символов)',
                        ],
                    ],
                    'required' => ['id'],
                ],
            ],
        ];
    }

    /**
     * Логирование ошибок MCP в logs/mcp.log
     */
    private function logError(string $message): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'mcp.log';
        $time = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[{$time}] {$message}\n", FILE_APPEND);
    }
}
