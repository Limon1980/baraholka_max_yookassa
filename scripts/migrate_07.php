<?php
/**
 * scripts/migrate_07.php — Применение миграции 07 (таблицы инкогнито-диалога)
 */
if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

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

$sqlFile = __DIR__ . '/../migrations/07_create_admin_conversations.sql';
if (!file_exists($sqlFile)) {
    echo "❌ Файл миграции не найден: {$sqlFile}\n";
    exit(1);
}

$rawSql = file_get_contents($sqlFile);

// Разделяем SQL по точке с запятой для надежного последовательного выполнения
$queries = array_filter(array_map('trim', explode(';', $rawSql)));

try {
    foreach ($queries as $query) {
        if (empty($query)) {
            continue;
        }
        $pdo->exec($query);
    }
    echo "✅ Migration 07 applied successfully!\n";
    echo "Таблицы admin_conversations и admin_conversation_messages готовы к работе.\n";
} catch (Exception $e) {
    echo "❌ Ошибка миграции: " . $e->getMessage() . "\n";
    exit(1);
}
