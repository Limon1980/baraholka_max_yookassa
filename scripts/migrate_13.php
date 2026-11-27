<?php
/**
 * scripts/migrate_13.php — Применение миграции 13 (таблица журнала автомодерации комментариев)
 * 
 * Запуск на боевом сервере: php scripts/migrate_13.php
 */
if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== [Миграция 13: Таблица comments_moderation_log] ===\n";

$db = Db::getInstance();
if (!$db->isConnected()) {
    echo "❌ Ошибка подключения к БД: " . $db->getLastError() . "\n";
    exit(1);
}

$pdo = $db->getPdo();
if (!$pdo) {
    echo "❌ PDO не инициализирован.\n";
    exit(1);
}

$sqlFile = __DIR__ . '/../migrations/13_comments_moderation.sql';
if (!file_exists($sqlFile)) {
    echo "❌ Файл миграции не найден: {$sqlFile}\n";
    exit(1);
}

$rawSql = file_get_contents($sqlFile);
$queries = array_filter(array_map('trim', explode(';', $rawSql)));

try {
    foreach ($queries as $query) {
        if (empty($query)) {
            continue;
        }
        $pdo->exec($query);
    }
    echo "✅ Migration 13 applied successfully!\n";
    echo "Таблица comments_moderation_log готова к работе.\n";
} catch (Exception $e) {
    echo "❌ Ошибка миграции: " . $e->getMessage() . "\n";
    exit(1);
}
