<?php
/**
 * classes/OpenRouterClient.php — HTTP-клиент для OpenRouter API
 * Поддерживает работу через локальный SOCKS5-прокси (socks5h://127.0.0.1:10800)
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

class OpenRouterClient {
    private string $apiKey;
    private string $model;
    private ?string $proxy;
    private int $connectTimeout;
    private int $timeout;
    private int $maxRetries;
    private int $retryDelayMs;
    private string $apiUrl;
    private ?\Closure $mockExecutor = null;
    private static ?\Closure $globalMockExecutor = null;

    public function __construct(
        ?string $apiKey = null,
        ?string $model = null,
        ?string $proxy = null,
        int $connectTimeout = 7,
        int $timeout = 20,
        ?int $maxRetries = null,
        ?int $retryDelayMs = null
    ) {
        $this->apiKey         = $apiKey ?? (defined('OPENROUTER_API_KEY') ? OPENROUTER_API_KEY : '');
        $this->model          = $model ?? (defined('OPENROUTER_MODEL') ? OPENROUTER_MODEL : 'google/gemini-2.5-flash-lite');
        $this->proxy          = $proxy ?? (defined('OPENROUTER_PROXY') ? OPENROUTER_PROXY : null);
        $this->connectTimeout = $connectTimeout;
        $this->timeout        = $timeout;
        $this->maxRetries     = max(1, $maxRetries ?? (defined('OPENROUTER_MAX_RETRIES') ? (int)OPENROUTER_MAX_RETRIES : 2));
        $this->retryDelayMs   = max(0, $retryDelayMs ?? (defined('OPENROUTER_RETRY_DELAY_MS') ? (int)OPENROUTER_RETRY_DELAY_MS : 1500));
        $this->apiUrl         = 'https://openrouter.ai/api/v1/chat/completions';
    }

    public function getMaxRetries(): int {
        return $this->maxRetries;
    }

    public function getRetryDelayMs(): int {
        return $this->retryDelayMs;
    }

    public function setMockExecutor(?\Closure $executor): void {
        $this->mockExecutor = $executor;
    }

    public static function setGlobalMockExecutor(?\Closure $executor): void {
        self::$globalMockExecutor = $executor;
    }

    /**
     * Выполнение cURL-запроса (с поддержкой мока для тестирования)
     * @return array [rawResponse, curlErrno, curlError, httpCode]
     */
    protected function executeRequest($ch): array {
        if ($this->mockExecutor !== null) {
            if (is_resource($ch) || (is_object($ch) && $ch instanceof \CurlHandle)) {
                curl_close($ch);
            }
            return ($this->mockExecutor)();
        }
        if (self::$globalMockExecutor !== null) {
            if (is_resource($ch) || (is_object($ch) && $ch instanceof \CurlHandle)) {
                curl_close($ch);
            }
            return (self::$globalMockExecutor)();
        }
        $rawResponse = curl_exec($ch);
        $curlErrno   = curl_errno($ch);
        $curlError   = curl_error($ch);
        $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$rawResponse, $curlErrno, $curlError, $httpCode];
    }

    /**
     * Выполнение запроса Chat Completion к OpenRouter
     *
     * @param array $messages Массив сообщений: [['role' => 'user', 'content' => '...']] или с массивом content для Vision
     * @param string|null $systemPrompt Системный промпт
     * @param float $temperature Температура (0.1 - 0.2)
     * @param bool $jsonFormat Требовать ответ в JSON-формате
     * @param string|null $modelOverride Переопределение модели
     * @param array|null $tools Схема инструментов для tool calling
     * @param string|array|null $toolChoice Режим выбора инструментов ('auto', 'required' или конкретная функция)
     * @return array [
     *     'success'     => bool,
     *     'content'     => ?string,
     *     'tool_calls'  => ?array,
     *     'raw'         => ?array,
     *     'error'       => ?string,
     *     'duration_ms' => int
     * ]
     */
    public function chatCompletion(
        array $messages,
        ?string $systemPrompt = null,
        float $temperature = 0.1,
        bool $jsonFormat = true,
        ?string $modelOverride = null,
        ?array $tools = null,
        string|array|null $toolChoice = null
    ): array {
        $startTime = microtime(true);
        $model = !empty($modelOverride) ? $modelOverride : $this->model;

        $requestMessages = [];
        if ($systemPrompt !== null && trim($systemPrompt) !== '') {
            $requestMessages[] = [
                'role'    => 'system',
                'content' => $systemPrompt,
            ];
        }

        foreach ($messages as $msg) {
            $requestMessages[] = $msg;
        }

        $payload = [
            'model'       => $model,
            'messages'    => $requestMessages,
            'temperature' => $temperature,
        ];

        // Поддержка tools (function calling)
        if (!empty($tools)) {
            $payload['tools'] = $tools;
            if ($toolChoice !== null) {
                $payload['tool_choice'] = $toolChoice;
            } else {
                $payload['tool_choice'] = 'auto';
            }
            // При использовании tools формат json_object не форсируется, чтобы не конфликтовать с tool_calls
        } elseif ($jsonFormat) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
            'X-Title: Baraholka MAX Bot AI Moderator',
        ];

        for ($attempt = 1; $attempt <= $this->maxRetries; $attempt++) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $this->apiUrl);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonPayload);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);
            curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            // Настройка SOCKS5-прокси при наличии
            if (!empty($this->proxy)) {
                $proxyUrl = $this->proxy;
                $parsed = parse_url($proxyUrl);

                if ($parsed !== false && isset($parsed['host'])) {
                    $proxyHost = $parsed['host'];
                    $proxyPort = $parsed['port'] ?? 10800;
                    $scheme    = $parsed['scheme'] ?? 'socks5h';

                    curl_setopt($ch, CURLOPT_PROXY, $proxyHost);
                    curl_setopt($ch, CURLOPT_PROXYPORT, (int)$proxyPort);
                    if (in_array(strtolower($scheme), ['socks5h', 'socks5'])) {
                        curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
                    }
                } else {
                    // Если указан просто хост:порт
                    $parts = explode(':', $proxyUrl);
                    curl_setopt($ch, CURLOPT_PROXY, $parts[0]);
                    if (isset($parts[1])) {
                        curl_setopt($ch, CURLOPT_PROXYPORT, (int)$parts[1]);
                    }
                    curl_setopt($ch, CURLOPT_PROXYTYPE, CURLPROXY_SOCKS5_HOSTNAME);
                }
            }

            [$rawResponse, $curlErrno, $curlError, $httpCode] = $this->executeRequest($ch);

            // Определение временных сбоев, требующих повтора (429 Rate Limit, 502, 503, 504, сетевые сбои cURL)
            $isTransient = ($curlErrno !== 0) || in_array($httpCode, [429, 502, 503, 504], true);

            if ($isTransient && $attempt < $this->maxRetries) {
                $this->logError(
                    "[OpenRouter Retry] Model: {$model}, Attempt {$attempt}/{$this->maxRetries} failed with HTTP {$httpCode}/errno {$curlErrno}. Retrying in {$this->retryDelayMs}ms...",
                    [
                        'attempt'    => $attempt,
                        'http_code'  => $httpCode,
                        'curl_errno' => $curlErrno,
                        'curl_error' => $curlError,
                        'model'      => $model,
                    ]
                );
                if ($this->retryDelayMs > 0) {
                    usleep($this->retryDelayMs * 1000);
                }
                continue;
            }

            $durationMs = (int)round((microtime(true) - $startTime) * 1000);

            if ($curlErrno !== 0) {
                $errText = "cURL error ({$curlErrno}): {$curlError}";
                $this->logError($errText, ['duration_ms' => $durationMs, 'model' => $model, 'attempts' => $attempt]);
                return [
                    'success'     => false,
                    'content'     => null,
                    'tool_calls'  => null,
                    'raw'         => null,
                    'error'       => $errText,
                    'duration_ms' => $durationMs,
                ];
            }

            $decoded = json_decode((string)$rawResponse, true);

            if ($httpCode !== 200 || !is_array($decoded)) {
                $errDetail = is_array($decoded) && isset($decoded['error']) 
                    ? (is_array($decoded['error']) ? ($decoded['error']['message'] ?? json_encode($decoded['error'])) : $decoded['error'])
                    : "HTTP {$httpCode}";
                $errText = "OpenRouter API error: {$errDetail}";
                $this->logError($errText, ['http_code' => $httpCode, 'response' => $rawResponse, 'attempts' => $attempt]);
                return [
                    'success'     => false,
                    'content'     => null,
                    'tool_calls'  => null,
                    'raw'         => $decoded,
                    'error'       => $errText,
                    'duration_ms' => $durationMs,
                ];
            }

            $messageChoice = $decoded['choices'][0]['message'] ?? [];
            $content = $messageChoice['content'] ?? null;
            $toolCalls = $messageChoice['tool_calls'] ?? null;

            return [
                'success'     => true,
                'content'     => $content,
                'tool_calls'  => $toolCalls,
                'raw'         => $decoded,
                'error'       => null,
                'duration_ms' => $durationMs,
            ];
        }

        // Страховочный выход при неожиданном завершении цикла
        $durationMs = (int)round((microtime(true) - $startTime) * 1000);
        return [
            'success'     => false,
            'content'     => null,
            'tool_calls'  => null,
            'raw'         => null,
            'error'       => 'Превышено количество попыток запроса к ИИ',
            'duration_ms' => $durationMs,
        ];
    }

    /**
     * Логирование ошибок в logs/ai_errors.log
     */
    private function logError(string $message, ?array $context = null): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'ai_errors.log';
        $time = date('Y-m-d H:i:s');
        $ctx = $context ? ' | context: ' . json_encode($context, JSON_UNESCAPED_UNICODE) : '';
        @file_put_contents($logFile, "[{$time}] {$message}{$ctx}\n", FILE_APPEND);
    }
}
