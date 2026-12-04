<?php
/**
 * scripts/cron_unpin_expired.php — Фоновый скрипт снятия просроченных закрепов в канале MAX
 * Запуск по расписанию через crontab раз в 5 минут:
 * * /5 * * * * php /path/to/yookassa-mcp-classifieds-agent/scripts/cron_unpin_expired.php >> /path/to/yookassa-mcp-classifieds-agent/logs/cron_pin.log 2>&1
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/PinnedPostService.php';

$startTime = microtime(true);
$timestamp = date('Y-m-d H:i:s');

echo "[{$timestamp}] Запуск проверки истекших закрепов в канале...\n";

try {
    $db = Db::getInstance();
    $maxClient = new MaxApiClient();
    $pinService = new PinnedPostService();

    $processed = $pinService->unpinExpired($maxClient, $db);
    $count = count($processed);

    $duration = round((microtime(true) - $startTime) * 1000, 2);
    echo "[{$timestamp}] Завершено за {$duration} мс. Снято закрепов: {$count}\n";

    if ($count > 0) {
        foreach ($processed as $item) {
            echo " - Закреп объявления #{$item['ad_id']} успешно снят в канале.\n";
        }
    }
} catch (\Throwable $e) {
    echo "[{$timestamp}] Ошибка при выполнении cron_unpin_expired: " . $e->getMessage() . "\n";
    error_log("[cron_unpin_expired Error] " . $e->getMessage());
    exit(1);
}

exit(0);
