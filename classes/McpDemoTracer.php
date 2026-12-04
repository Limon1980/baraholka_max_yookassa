<?php
/**
 * classes/McpDemoTracer.php — Подсистема прозрачной трассировки ЮKassa MCP и ИИ-агента
 *
 * Записывает структурированные события в формате JSON Lines (logs/mcp_demo_trace.jsonl),
 * маскирует секретные токены и форматирует компактные карточки телеметрии для MAX.
 */

class McpDemoTracer {
    private static ?McpDemoTracer $instance = null;
    private string $logFile;

    public function __construct(?string $logFile = null) {
        $botDir = defined('BOT_DIR') ? BOT_DIR : __DIR__ . '/../';
        $this->logFile = $logFile ?? ($botDir . 'logs/mcp_demo_trace.jsonl');
    }

    public static function getInstance(): self {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Получить путь к файлу лога трассировки
     */
    public function getLogFile(): string {
        return $this->logFile;
    }

    /**
     * Надежное маскирование Bearer-токенов и API-ключей в строках и массивах
     */
    public function maskSecret(mixed $data): mixed {
        if (is_string($data)) {
            $masked = preg_replace('/Bearer\s+[A-Za-z0-9\-._~+\/=]+/i', 'Bearer ***MASKED***', $data);
            $masked = preg_replace('/\bsk-or-(?:v1-)?[A-Za-z0-9\-._]+/i', '***MASKED***', (string)$masked);
            $masked = preg_replace('/\b(?:live|test)_[A-Za-z0-9\-._]{10,}/i', '***MASKED***', (string)$masked);
            $masked = preg_replace('/(Authorization:\s*)([^\r\n]{20,})/i', '$1***MASKED***', (string)$masked);
            return $masked;
        }

        if (is_array($data)) {
            $sensitiveKeys = ['token', 'secret', 'key', 'authorization', 'mcptoken', 'apikey', 'password'];
            $result = [];
            foreach ($data as $k => $v) {
                $keyLower = strtolower((string)$k);
                $isSensitiveKey = false;
                foreach ($sensitiveKeys as $sk) {
                    if ($keyLower === $sk || str_contains($keyLower, $sk)) {
                        $isSensitiveKey = true;
                        break;
                    }
                }

                if ($isSensitiveKey && is_string($v) && $v !== '') {
                    $result[$k] = str_starts_with(strtolower($v), 'bearer ')
                        ? 'Bearer ***MASKED***'
                        : '***MASKED***';
                } else {
                    $result[$k] = $this->maskSecret($v);
                }
            }
            return $result;
        }

        return $data;
    }

    /**
     * Базовый метод записи события в JSONL
     */
    public function writeTrace(int $adId, string $step, array $data, ?string $traceId = null): array {
        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        $record = [
            'timestamp' => date('c'),
            'trace_id'  => $traceId ?: ('mcp_' . $adId . '_' . substr(md5(uniqid((string)$adId, true)), 0, 8)),
            'ad_id'     => $adId,
            'step'      => $step,
            'data'      => $this->maskSecret($data),
        ];

        $jsonLine = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        @file_put_contents($this->logFile, $jsonLine, FILE_APPEND | LOCK_EX);

        return $record;
    }

    /**
     * Шаг 1: Фиксация процесса обнаружения инструментов ЮKassa MCP
     */
    public function logToolsDiscovery(
        int $adId,
        string $source,
        int $totalToolsCount,
        array $toolsPassedToLlm,
        ?int $cacheAgeSeconds = null,
        ?string $traceId = null,
        string $endpoint = 'https://mcp.yookassa.ru'
    ): array {
        return $this->writeTrace($adId, 'mcp_tools_discovery', [
            'source'              => $source,
            'endpoint'            => $endpoint,
            'cache_age_seconds'   => $cacheAgeSeconds ?? 0,
            'total_tools_count'   => $totalToolsCount,
            'tools_passed_to_llm' => array_values($toolsPassedToLlm),
        ], $traceId);
    }

    /**
     * Шаг 2: Фиксация мультимодального анализа и решения LLM (tool_calls)
     */
    public function logAgentDecision(
        int $adId,
        string $model,
        int $photosCount,
        array $photosTypes,
        int $durationMs,
        bool $approved,
        ?string $toolCallName,
        ?array $toolCallArgs,
        ?string $refusalReason = null,
        ?array $rawToolCalls = null,
        ?string $traceId = null
    ): array {
        return $this->writeTrace($adId, 'llm_agent_decision', [
            'model'          => $model,
            'photos_count'   => $photosCount,
            'photos_types'   => array_values($photosTypes),
            'duration_ms'    => $durationMs,
            'approved'       => $approved,
            'tool_call_name' => $toolCallName,
            'tool_call_args' => $toolCallArgs,
            'refusal_reason' => $refusalReason,
            'raw_tool_calls' => $rawToolCalls,
        ], $traceId);
    }

    /**
     * Шаг 3: Фиксация отправки JSON-RPC 2.0 запроса на сервер ЮKassa MCP
     */
    public function logRpcRequest(
        int $adId,
        string $toolName,
        array $arguments,
        string $endpoint = 'https://mcp.yookassa.ru',
        ?string $traceId = null
    ): array {
        return $this->writeTrace($adId, 'mcp_rpc_request', [
            'endpoint'    => $endpoint,
            'method'      => 'tools/call',
            'tool_name'   => $toolName,
            'headers'     => ['Authorization: Bearer ***MASKED***'],
            'rpc_payload' => [
                'jsonrpc' => '2.0',
                'id'      => 2,
                'method'  => 'tools/call',
                'params'  => [
                    'name'      => $toolName,
                    'arguments' => $arguments,
                ],
            ],
        ], $traceId);
    }

    /**
     * Шаг 4: Фиксация ответа MCP-сервера ЮKassa
     */
    public function logRpcResponse(
        int $adId,
        int $httpCode,
        int $durationMs,
        bool $success,
        ?string $paymentId,
        ?string $confirmationUrl,
        ?string $error = null,
        ?string $traceId = null
    ): array {
        return $this->writeTrace($adId, 'mcp_rpc_response', [
            'http_code'        => $httpCode,
            'duration_ms'      => $durationMs,
            'success'          => $success,
            'payment_id'       => $paymentId,
            'confirmation_url' => $confirmationUrl,
            'error'            => $error,
        ], $traceId);
    }

    /**
     * Шаг 5: Фиксация проверки статуса платежа (tools/call -> get_payment)
     */
    public function logPaymentVerify(
        int $adId,
        string $paymentId,
        int $httpCode,
        int $durationMs,
        string $status,
        ?string $error = null,
        ?string $traceId = null
    ): array {
        return $this->writeTrace($adId, 'mcp_payment_verify', [
            'mcp_payment_id' => $paymentId,
            'rpc_method'     => 'tools/call -> get_payment',
            'http_code'      => $httpCode,
            'duration_ms'    => $durationMs,
            'status'         => $status,
            'error'          => $error,
        ], $traceId);
    }

    /**
     * Чтение трейсов конкретного объявления из JSONL-журнала
     */
    public function getTracesByAd(int $adId, int $limit = 50): array {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $lines = @file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $matched = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded) && (int)($decoded['ad_id'] ?? 0) === $adId) {
                $matched[] = $decoded;
            }
        }

        if ($limit > 0 && count($matched) > $limit) {
            return array_slice($matched, -$limit);
        }
        return $matched;
    }

    /**
     * Чтение последних записей из JSONL-журнала
     */
    public function getLastTraces(int $limit = 20): array {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $lines = @file($this->logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (!is_array($lines)) {
            return [];
        }

        $records = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $records[] = $decoded;
            }
        }

        if ($limit > 0 && count($records) > $limit) {
            return array_slice($records, -$limit);
        }
        return $records;
    }

    /**
     * Получить ad_id последней записанной операции
     */
    public function getLastAdId(): ?int {
        $last = $this->getLastTraces(1);
        if (empty($last)) {
            return null;
        }
        $adId = $last[0]['ad_id'] ?? null;
        return $adId !== null ? (int)$adId : null;
    }

    /**
     * Форматирование компактной карточки телеметрии для админ-чата MAX
     */
    public function formatTelemetryCard(array $summary): string {
        $adId        = (int)($summary['ad_id'] ?? 0);
        if ($adId === 0 && !empty($summary['trace_id']) && preg_match('/mcp_(\d+)_/', (string)$summary['trace_id'], $m)) {
            $adId = (int)$m[1];
        }
        $source      = htmlspecialchars((string)($summary['source'] ?? 'cache'), ENT_QUOTES, 'UTF-8');
        $cacheAge    = (int)($summary['cache_age'] ?? 0);
        $cacheInfo   = $source === 'cache' ? "возраст кэша: {$cacheAge} сек." : "endpoint: https://mcp.yookassa.ru";
        $totalTools  = (int)($summary['total_tools'] ?? 0);
        $toolsPassed = htmlspecialchars(implode(', ', $summary['tools_passed'] ?? ['create_payment']), ENT_QUOTES, 'UTF-8');
        $model       = htmlspecialchars((string)($summary['model'] ?? 'unknown'), ENT_QUOTES, 'UTF-8');
        $textLen     = (int)($summary['text_len'] ?? 0);
        $photosCount = (int)($summary['photos_count'] ?? 0);
        $llmDuration = (int)($summary['llm_duration'] ?? 0);
        $approved    = !empty($summary['approved']);

        $card = "🧠 <b>Трейс ИИ-агента и ЮKassa MCP (#{$adId})</b>\n\n"
            . "🛠 <b>1. Схема MCP инструментов:</b>\n"
            . "• Источник: <code>{$source}</code> ({$cacheInfo})\n"
            . "• Доступно в MCP: <b>{$totalTools} tools</b>\n"
            . "• Передано в LLM: <code>{$toolsPassed}</code>\n\n"
            . "👁 <b>2. Мультимодальный Vision-анализ:</b>\n"
            . "• Модель: <code>{$model}</code>\n"
            . "• Вход: текст ({$textLen} симв.) + <b>{$photosCount} фото</b>\n"
            . "• Время анализа: <b>{$llmDuration} мс</b>\n";

        if (!$approved) {
            $refusalReason = htmlspecialchars((string)($summary['refusal_reason'] ?? 'Нарушение правил безопасности'), ENT_QUOTES, 'UTF-8');
            $card .= "• Вердикт безопасности: ❌ <b>ОТКЛОНЕНО</b>\n"
                . "• Причина отказа: <i>{$refusalReason}</i>\n\n"
                . "⛔ <b>Инструмент create_payment не вызывался (заблокировано политикой безопасности)</b>";
            return $card;
        }

        $toolCallName  = htmlspecialchars((string)($summary['tool_call_name'] ?? 'create_payment'), ENT_QUOTES, 'UTF-8');
        $toolArgs      = $summary['tool_call_args'] ?? [];
        $formattedArgs = htmlspecialchars(
            json_encode($this->maskSecret($toolArgs), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ENT_QUOTES,
            'UTF-8'
        );
        $httpCode    = (int)($summary['mcp_http_code'] ?? 200);
        $mcpDuration = (int)($summary['mcp_duration'] ?? 0);
        $paymentId   = htmlspecialchars((string)($summary['payment_id'] ?? ''), ENT_QUOTES, 'UTF-8');
        $transport   = htmlspecialchars((string)($summary['transport'] ?? 'mcp'), ENT_QUOTES, 'UTF-8');

        $payMethodType = $toolArgs['payment_method_data']['type'] ?? null;
        $payMethodLabel = ($payMethodType === 'sbp')
            ? 'СБП (Система быстрых платежей)'
            : 'ЮKassa (банковская карта, СБП и др.)';

        $card .= "• Вердикт безопасности: ✅ <b>ОДОБРЕНО</b> (коммерция разрешена)\n\n"
            . "🤖 <b>3. Автономное решение LLM (Tool Call):</b>\n"
            . "• Вызвана функция: <code>{$toolCallName}</code>\n"
            . "• Аргументы от нейросети:\n"
            . "<pre>{$formattedArgs}</pre>\n\n"
            . "⚡️ <b>4. Вызов ЮKassa MCP (JSON-RPC 2.0):</b>\n"
            . "• Endpoint: <code>https://mcp.yookassa.ru</code> (транспорт: <code>{$transport}</code>)\n"
            . "• Статус: <b>{$httpCode} OK</b> ({$mcpDuration} мс)\n"
            . "• Payment ID: <code>{$paymentId}</code>\n"
            . "• Способ оплаты: <b>{$payMethodLabel}</b>";

        return $card;
    }

    /**
     * Форматирование мини-отчета при проверке статуса оплаты (check_pin_pay_)
     */
    public function formatVerifyCard(int $adId, string $paymentId, int $httpCode, int $durationMs, string $status): string {
        $pidEsc    = htmlspecialchars($paymentId, ENT_QUOTES, 'UTF-8');
        $statusEsc = htmlspecialchars($status, ENT_QUOTES, 'UTF-8');
        $statusBadge = match ($status) {
            'succeeded' => '✅',
            'canceled'  => '❌',
            default     => '⏳',
        };

        return "🔍 <b>Трейс проверки оплаты ЮKassa MCP (#{$adId})</b>\n\n"
            . "• Метод MCP: <code>tools/call</code> → <code>get_payment</code>\n"
            . "• Endpoint: <code>https://mcp.yookassa.ru</code>\n"
            . "• Payment ID: <code>{$pidEsc}</code>\n"
            . "• HTTP ответ: <b>{$httpCode} OK</b> ({$durationMs} мс)\n"
            . "• Статус платежа: <b>{$statusEsc}</b> {$statusBadge}";
    }
}
