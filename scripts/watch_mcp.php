<?php
/**
 * scripts/watch_mcp.php — Интерактивный консольный монитор работы ИИ-агента и ЮKassa MCP
 *
 * Читает logs/mcp_demo_trace.jsonl в реальном времени (аналог tail -f)
 * и форматирует каждый из 5 шагов MCP-пайплайна в цветной блок для демонстрации жюри.
 *
 * Использование:
 *   php scripts/watch_mcp.php [--last=8] [--once] [--no-color] [--file=path/to/trace.jsonl]
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

/**
 * Форматирование одной записи из mcp_demo_trace.jsonl в человекочитаемый блок
 */
function formatMcpTraceEvent(array $record, bool $useColors = true): string {
    $cReset  = $useColors ? "\033[0m" : '';
    $cBold   = $useColors ? "\033[1m" : '';
    $cDim    = $useColors ? "\033[2m" : '';
    $cCyan   = $useColors ? "\033[36m" : '';
    $cBlue   = $useColors ? "\033[34m" : '';
    $cGreen  = $useColors ? "\033[32m" : '';
    $cYellow = $useColors ? "\033[33m" : '';
    $cRed    = $useColors ? "\033[31m" : '';
    $cMag    = $useColors ? "\033[35m" : '';

    $tsRaw = (string)($record['timestamp'] ?? '');
    $timeStr = $tsRaw !== '' ? date('H:i:s', strtotime($tsRaw) ?: time()) : date('H:i:s');
    $adId = (int)($record['ad_id'] ?? 0);
    $step = (string)($record['step'] ?? 'unknown');
    $d = is_array($record['data'] ?? null) ? $record['data'] : [];

    $headerPrefix = "{$cDim}[{$timeStr}]{$cReset} {$cBold}#{$adId}{$cReset}";

    switch ($step) {
        case 'mcp_tools_discovery':
            $source = (string)($d['source'] ?? 'cache');
            $total = (int)($d['total_tools_count'] ?? 0);
            $passed = implode(', ', is_array($d['tools_passed_to_llm'] ?? null) ? $d['tools_passed_to_llm'] : []);
            $endpoint = (string)($d['endpoint'] ?? 'https://mcp.yookassa.ru');
            return "{$headerPrefix} {$cCyan}🛠  [1/5] MCP TOOLS DISCOVERY{$cReset}\n"
                . "   • Источник: {$cBold}{$source}{$cReset} ({$endpoint})\n"
                . "   • Инструментов в MCP: {$total} | Передано в LLM: {$cCyan}{$passed}{$cReset}\n";

        case 'llm_agent_decision':
            $model = (string)($d['model'] ?? 'unknown');
            $photos = (int)($d['photos_count'] ?? 0);
            $durMs = (int)($d['duration_ms'] ?? 0);
            $approved = !empty($d['approved']);
            $verdict = $approved ? "{$cGreen}ОДОБРЕНО{$cReset}" : "{$cRed}ОТКЛОНЕНО{$cReset}";
            $toolName = (string)($d['tool_call_name'] ?? 'none');
            $out = "{$headerPrefix} {$cMag}🤖 [2/5] LLM AGENT DECISION{$cReset}\n"
                . "   • Модель: {$cBold}{$model}{$cReset} | Фото: {$photos} | Анализ: {$durMs} мс\n"
                . "   • Вердикт: {$verdict} | Tool Call: {$cMag}{$toolName}{$cReset}\n";
            if ($approved && !empty($d['tool_call_args']) && is_array($d['tool_call_args'])) {
                $argsJson = json_encode($d['tool_call_args'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $out .= "   • Аргументы: {$cDim}{$argsJson}{$cReset}\n";
            } elseif (!$approved && !empty($d['refusal_reason'])) {
                $out .= "   • Причина: {$cRed}{$d['refusal_reason']}{$cReset}\n";
            }
            return $out;

        case 'mcp_rpc_request':
            $endpoint = (string)($d['endpoint'] ?? 'https://mcp.yookassa.ru');
            $method = (string)($d['method'] ?? 'tools/call');
            $toolName = (string)($d['tool_name'] ?? 'create_payment');
            $headers = is_array($d['headers'] ?? null) ? implode('; ', $d['headers']) : 'Authorization: Bearer ***MASKED***';
            return "{$headerPrefix} {$cBlue}📤 [3/5] MCP RPC REQUEST{$cReset}\n"
                . "   • POST {$endpoint} ({$cBold}{$method} -> {$toolName}{$cReset})\n"
                . "   • Заголовки: {$cDim}{$headers}{$cReset}\n";

        case 'mcp_rpc_response':
            $httpCode = (int)($d['http_code'] ?? 200);
            $durMs = (int)($d['duration_ms'] ?? 0);
            $success = !empty($d['success']);
            $pid = (string)($d['payment_id'] ?? '');
            $url = (string)($d['confirmation_url'] ?? '');
            $statusBadge = $success ? "{$cGreen}HTTP {$httpCode} OK{$cReset}" : "{$cRed}HTTP {$httpCode} ERROR{$cReset}";
            $out = "{$headerPrefix} {$cGreen}📥 [4/5] MCP RPC RESPONSE{$cReset}\n"
                . "   • Статус: {$statusBadge} ({$durMs} мс)\n";
            if ($pid !== '') {
                $out .= "   • payment_id: {$cBold}{$pid}{$cReset}\n";
            }
            if ($url !== '') {
                $out .= "   • confirmation_url: {$cCyan}{$url}{$cReset}\n";
            }
            if (!empty($d['error'])) {
                $out .= "   • Ошибка: {$cRed}{$d['error']}{$cReset}\n";
            }
            return $out;

        case 'mcp_payment_verify':
            $rpcMethod = (string)($d['rpc_method'] ?? 'tools/call -> get_payment');
            $httpCode = (int)($d['http_code'] ?? 200);
            $durMs = (int)($d['duration_ms'] ?? 0);
            $status = (string)($d['status'] ?? 'pending');
            $pid = (string)($d['mcp_payment_id'] ?? '');
            $statusColor = match ($status) {
                'succeeded' => $cGreen . '✅ succeeded' . $cReset,
                'canceled'  => $cRed . '❌ canceled' . $cReset,
                default     => $cYellow . '⏳ ' . $status . $cReset,
            };
            return "{$headerPrefix} {$cYellow}🔍 [5/5] MCP PAYMENT VERIFY{$cReset}\n"
                . "   • Метод: {$rpcMethod} | HTTP {$httpCode} ({$durMs} мс)\n"
                . "   • payment_id: {$pid} | Итог: {$cBold}{$statusColor}{$cReset}\n";

        default:
            $json = json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return "{$headerPrefix} {$cDim}[{$step}] {$json}{$cReset}\n";
    }
}

/**
 * Разбор строки JSONL и форматирование при валидном JSON
 */
function formatMcpTraceLine(string $line, bool $useColors = true): ?string {
    $trimmed = trim($line);
    if ($trimmed === '') {
        return null;
    }
    $decoded = json_decode($trimmed, true);
    if (!is_array($decoded)) {
        return null;
    }
    return formatMcpTraceEvent($decoded, $useColors);
}

// Запуск интерактивного монитора только при прямом CLI-вызове
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = $argv ?? [];
    $lastCount = 8;
    $onceMode = in_array('--once', $args, true);
    $useColors = !in_array('--no-color', $args, true);
    $botDir = defined('BOT_DIR') ? BOT_DIR : __DIR__ . '/../';
    $traceFile = rtrim($botDir, '/\\') . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'mcp_demo_trace.jsonl';

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--last=')) {
            $lastCount = max(0, (int)substr($arg, strlen('--last=')));
        } elseif (str_starts_with($arg, '--file=')) {
            $traceFile = substr($arg, strlen('--file='));
        }
    }

    $cBold = $useColors ? "\033[1m" : '';
    $cCyan = $useColors ? "\033[36m" : '';
    $cDim  = $useColors ? "\033[2m" : '';
    $cReset = $useColors ? "\033[0m" : '';

    echo "{$cBold}{$cCyan}============================================================{$cReset}\n";
    echo "{$cBold}  📡 ЮKassa MCP & AI Agent Live Monitor{$cReset}\n";
    echo "{$cDim}  Файл: {$traceFile}{$cReset}\n";
    echo "{$cBold}{$cCyan}============================================================{$cReset}\n\n";

    $offset = 0;

    if (file_exists($traceFile)) {
        $lines = @file($traceFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (is_array($lines) && !empty($lines) && $lastCount > 0) {
            $tail = array_slice($lines, -$lastCount);
            foreach ($tail as $line) {
                $formatted = formatMcpTraceLine($line, $useColors);
                if ($formatted !== null) {
                    echo $formatted . "\n";
                }
            }
        }
        $offset = (int)@filesize($traceFile);
    } else {
        echo "{$cDim}[Ожидание появления файла {$traceFile}...]{$cReset}\n\n";
    }

    if ($onceMode) {
        exit(0);
    }

    // Бесконечный цикл слежения за новыми событиями (раз в 1 секунду)
    while (true) {
        clearstatcache(true, $traceFile);
        if (file_exists($traceFile)) {
            $currentSize = (int)@filesize($traceFile);
            // Обработка усечения/ротации файла
            if ($currentSize < $offset) {
                $offset = 0;
            }
            if ($currentSize > $offset) {
                $fp = @fopen($traceFile, 'r');
                if ($fp) {
                    fseek($fp, $offset);
                    while (($line = fgets($fp)) !== false) {
                        $formatted = formatMcpTraceLine($line, $useColors);
                        if ($formatted !== null) {
                            echo $formatted . "\n";
                        }
                    }
                    $offset = ftell($fp);
                    fclose($fp);
                }
            }
        }
        sleep(1);
    }
}
