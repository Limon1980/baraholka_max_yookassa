<?php
/**
 * scripts/migrate_29.php — Идемпотентная миграция базы данных для задачи 29:
 * Добавление колонок source_type, source_channel, source_message_id и уникального индекса uniq_source_msg
 * в таблицу base_baraholka для работы парсера донорских каналов MAX.
 *
 * Запуск на сервере: php scripts/migrate_29.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== [Миграция 29: Поля источника парсера в base_baraholka] ===\n";

$db = Db::getInstance();
if (!$db->isConnected()) {
    echo "❌ Ошибка подключения к базе данных: " . $db->getLastError() . "\n";
    exit(1);
}

$pdo = $db->getPdo();
if (!$pdo) {
    echo "❌ PDO не инициализирован.\n";
    exit(1);
}

/**
 * Проверка наличия колонки в таблице
 */
function columnExists29(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("
            SELECT 1
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND COLUMN_NAME = :col
            LIMIT 1
        ");
        $stmt->execute([':table' => $table, ':col' => $column]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        try {
            $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE :col");
            $stmt->execute([':col' => $column]);
            return (bool)$stmt->fetch();
        } catch (Exception $e2) {
            return false;
        }
    }
}

/**
 * Проверка наличия индекса в таблице
 */
function indexExists29(PDO $pdo, string $table, string $indexName): bool {
    try {
        $stmt = $pdo->prepare("
            SELECT 1
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = :table
              AND INDEX_NAME = :idx
            LIMIT 1
        ");
        $stmt->execute([':table' => $table, ':idx' => $indexName]);
        return (bool)$stmt->fetchColumn();
    } catch (Exception $e) {
        try {
            $stmt = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = :idx");
            $stmt->execute([':idx' => $indexName]);
            return (bool)$stmt->fetch();
        } catch (Exception $e2) {
            return false;
        }
    }
}

echo "\n[1/2] Проверка и расширение полей таблицы `base_baraholka`...\n";

$columns = [
    'source_type' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `source_type` VARCHAR(32) NOT NULL DEFAULT 'bot' COMMENT 'Источник объявления: bot, parser' AFTER `chat_id`",
        'label' => 'source_type (VARCHAR 32)',
    ],
    'source_channel' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `source_channel` VARCHAR(128) DEFAULT NULL COMMENT 'ID или username донорского канала' AFTER `source_type`",
        'label' => 'source_channel (VARCHAR 128)',
    ],
    'source_message_id' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `source_message_id` VARCHAR(128) DEFAULT NULL COMMENT 'ID сообщения в донорском канале' AFTER `source_channel`",
        'label' => 'source_message_id (VARCHAR 128)',
    ],
];

foreach ($columns as $columnName => $config) {
    if (!columnExists29($pdo, 'base_baraholka', $columnName)) {
        try {
            $pdo->exec($config['sql']);
            echo "  + Добавлена колонка `{$config['label']}`\n";
        } catch (Exception $e) {
            echo "  ❌ Ошибка добавления колонки `{$columnName}`: " . $e->getMessage() . "\n";
            exit(1);
        }
    } else {
        echo "  ℹ Колонка `{$columnName}` уже существует, пропуск.\n";
    }
}

echo "\n[2/2] Проверка и создание уникального индекса `uniq_source_msg`...\n";

if (!indexExists29($pdo, 'base_baraholka', 'uniq_source_msg')) {
    try {
        $pdo->exec("ALTER TABLE `base_baraholka` ADD UNIQUE KEY `uniq_source_msg` (`source_channel`, `source_message_id`)");
        echo "  + Создан индекс `uniq_source_msg (source_channel, source_message_id)`\n";
    } catch (Exception $e) {
        echo "  ❌ Ошибка создания индекса `uniq_source_msg`: " . $e->getMessage() . "\n";
        exit(1);
    }
} else {
    echo "  ℹ Индекс `uniq_source_msg` уже существует, пропуск.\n";
}

echo "\n✅ Миграция 29 успешно завершена!\n";
