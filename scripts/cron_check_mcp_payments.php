<?php
/**
 * scripts/cron_check_mcp_payments.php — Автопроверка ожидающих MCP-платежей за закреп
 *
 * Режимы запуска:
 * 1) Однократный проход (для crontab раз в минуту):
 *    php scripts/cron_check_mcp_payments.php
 * 2) Демо-демон с коротким интервалом (для живого показа на хакатоне):
 *    php scripts/cron_check_mcp_payments.php --watch [--interval=5]
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/YooKassaMcpClient.php';
require_once __DIR__ . '/../classes/McpDemoTracer.php';
require_once __DIR__ . '/../classes/PinnedPostService.php';

/**
 * Выполнение одного прохода проверки ожидающих MCP-платежей
 *
 * @return array{checked: int, paid: int, pending: int}
 */
function runMcpPaymentsCheckPass(
    Db $db,
    PinnedPostService $pinService,
    MaxApiClient $maxClient,
    YooKassaMcpClient $mcpClient,
    McpDemoTracer $tracer,
    bool $quiet = false
): array {
    $pendingAds = $db->getPendingMcpPinAds(10);
    $checked = 0;
    $paidCount = 0;
    $pendingCount = 0;

    foreach ($pendingAds as $ad) {
        $adId = (int)($ad['id'] ?? 0);
        $chatId = (string)($ad['chat_id'] ?? '');
        if ($adId <= 0) {
            continue;
        }

        $checked++;
        $res = $pinService->checkAndProcessPayment(
            $adId,
            $chatId,
            $db,
            $maxClient,
            $mcpClient,
            $tracer,
            false
        );

        if (!empty($res['paid']) && empty($res['already_processed'])) {
            $paidCount++;
            if (!$quiet) {
                $ts = date('H:i:s');
                $pid = $res['payment_id'] ?? '';
                echo "[{$ts}] ✅ Оплата подтверждена для объявления #{$adId} (payment_id={$pid})\n";
            }
        } elseif (empty($res['paid'])) {
            $pendingCount++;
            if (!$quiet) {
                $ts = date('H:i:s');
                $st = $res['status'] ?? 'pending';
                echo "[{$ts}] ⏳ Объявление #{$adId}: статус платежа = {$st}\n";
            }
        }
    }

    return [
        'checked' => $checked,
        'paid'    => $paidCount,
        'pending' => $pendingCount,
    ];
}

// Запуск CLI-процесса только при прямом вызове скрипта
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $args = $argv ?? [];
    $watchMode = in_array('--watch', $args, true);
    $interval = 5;
    $maxIterations = 0; // 0 = бесконечно в режиме --watch

    foreach ($args as $arg) {
        if (str_starts_with($arg, '--interval=')) {
            $interval = max(1, (int)substr($arg, strlen('--interval=')));
        } elseif (str_starts_with($arg, '--max-iterations=')) {
            $maxIterations = max(0, (int)substr($arg, strlen('--max-iterations=')));
        }
    }

    $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    $lockPath = rtrim($logDir, '/\\') . DIRECTORY_SEPARATOR . 'cron_check_mcp_payments.lock';
    $lockFp = @fopen($lockPath, 'c+');
    if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
        echo "[" . date('Y-m-d H:i:s') . "] Другой экземпляр cron_check_mcp_payments уже запущен. Выход.\n";
        if ($lockFp) {
            @fclose($lockFp);
        }
        exit(0);
    }

    $timestamp = date('Y-m-d H:i:s');
    if ($watchMode) {
        echo "[{$timestamp}] Запуск автопроверки MCP-платежей в режиме --watch (интервал {$interval} сек.)...\n";
    } else {
        echo "[{$timestamp}] Однократный запуск проверки ожидающих MCP-платежей...\n";
    }

    try {
        $db = Db::getInstance();
        $maxClient = new MaxApiClient();
        $mcpClient = new YooKassaMcpClient();
        $tracer = McpDemoTracer::getInstance();
        $pinService = new PinnedPostService();

        $iteration = 0;
        do {
            $iteration++;
            $stats = runMcpPaymentsCheckPass($db, $pinService, $maxClient, $mcpClient, $tracer, $watchMode && $iteration > 1);

            if (!$watchMode) {
                $ts = date('Y-m-d H:i:s');
                echo "[{$ts}] Проверено: {$stats['checked']}, оплачено: {$stats['paid']}, ожидают: {$stats['pending']}\n";
                break;
            }

            if ($maxIterations > 0 && $iteration >= $maxIterations) {
                break;
            }

            sleep($interval);
        } while (true);
    } catch (\Throwable $e) {
        echo "[" . date('Y-m-d H:i:s') . "] Ошибка cron_check_mcp_payments: " . $e->getMessage() . "\n";
        error_log("[cron_check_mcp_payments Error] " . $e->getMessage());
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
        exit(1);
    }

    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
    exit(0);
}
