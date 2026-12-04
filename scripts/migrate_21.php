<?php
/**
 * scripts/migrate_21.php — Идемпотентная миграция базы данных для задачи 21:
 * 1. Добавление колонок платных закрепов и MCP-платежей ЮKassa в таблицу base_baraholka.
 * 2. Добавление индексов для быстрой выборки слотов, броней и крона.
 * 3. Добавление колонки photo_url в таблицу base_photo_baraholka для Vision LLM.
 *
 * Запуск на сервере: php scripts/migrate_21.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== [Миграция 21: Платные закрепы постов через ЮKassa MCP и Vision LLM] ===\n";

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
 * Вспомогательная функция проверки наличия колонки через information_schema с fallback на SHOW COLUMNS
 */
function columnExists(PDO $pdo, string $table, string $column): bool {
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
 * Вспомогательная функция проверки наличия индекса через information_schema с fallback на SHOW INDEX
 */
function indexExists(PDO $pdo, string $table, string $indexName): bool {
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

echo "\n[1/3] Проверка и расширение полей таблицы `base_baraholka`...\n";

$columns = [
    'pin_duration_hours' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pin_duration_hours` INT DEFAULT NULL COMMENT 'Длительность закрепа в часах (6, 12, 24)'",
        'label' => 'pin_duration_hours (INT)',
    ],
    'pin_price' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pin_price` DECIMAL(10,2) DEFAULT NULL COMMENT 'Стоимость закрепа в рублях'",
        'label' => 'pin_price (DECIMAL 10,2)',
    ],
    'pin_status' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pin_status` ENUM('none', 'pending_payment', 'paid', 'active', 'expired', 'cancelled') NOT NULL DEFAULT 'none' COMMENT 'Статус закрепа в канале'",
        'label' => 'pin_status (ENUM)',
    ],
    'pin_reserved_at' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pin_reserved_at` DATETIME DEFAULT NULL COMMENT 'Время брони слота закрепа (таймаут оплаты 15 минут)'",
        'label' => 'pin_reserved_at (DATETIME)',
    ],
    'pin_until' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pin_until` DATETIME DEFAULT NULL COMMENT 'Время окончания закрепа в топе канала'",
        'label' => 'pin_until (DATETIME)',
    ],
    'pinned_at' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pinned_at` DATETIME DEFAULT NULL COMMENT 'Время фактической публикации и закрепа'",
        'label' => 'pinned_at (DATETIME)',
    ],
    'pinned_message_id' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `pinned_message_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID закрепленного сообщения mid в MAX'",
        'label' => 'pinned_message_id (VARCHAR 64)',
    ],
    'mcp_payment_id' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `mcp_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа ЮKassa, созданного через MCP'",
        'label' => 'mcp_payment_id (VARCHAR 64)',
    ],
    'mcp_payment_url' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `mcp_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты из MCP'",
        'label' => 'mcp_payment_url (VARCHAR 512)',
    ],
];

foreach ($columns as $columnName => $config) {
    if (!columnExists($pdo, 'base_baraholka', $columnName)) {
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

echo "\n[2/3] Проверка и создание индексов в `base_baraholka`...\n";

$indexes = [
    'idx_pin_status' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_pin_status` (`pin_status`)",
        'label' => 'idx_pin_status (pin_status)',
    ],
    'idx_pin_reserved' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_pin_reserved` (`pin_reserved_at`)",
        'label' => 'idx_pin_reserved (pin_reserved_at)',
    ],
    'idx_pin_until' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_pin_until` (`pin_until`)",
        'label' => 'idx_pin_until (pin_until)',
    ],
    'idx_mcp_payment' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_mcp_payment` (`mcp_payment_id`)",
        'label' => 'idx_mcp_payment (mcp_payment_id)',
    ],
];

foreach ($indexes as $indexName => $config) {
    if (!indexExists($pdo, 'base_baraholka', $indexName)) {
        try {
            $pdo->exec($config['sql']);
            echo "  + Создан индекс `{$config['label']}`\n";
        } catch (Exception $e) {
            echo "  ❌ Ошибка создания индекса `{$indexName}`: " . $e->getMessage() . "\n";
            exit(1);
        }
    } else {
        echo "  ℹ Индекс `{$indexName}` уже существует, пропуск.\n";
    }
}

echo "\n[3/3] Проверка и расширение таблицы `base_photo_baraholka`...\n";

if (!columnExists($pdo, 'base_photo_baraholka', 'photo_url')) {
    try {
        $pdo->exec("ALTER TABLE `base_photo_baraholka` ADD COLUMN `photo_url` VARCHAR(1024) DEFAULT NULL COMMENT 'Прямой URL файла в облаке MAX для Vision LLM'");
        echo "  + Добавлена колонка `photo_url (VARCHAR 1024)` в `base_photo_baraholka`\n";
    } catch (Exception $e) {
        echo "  ❌ Ошибка добавления колонки photo_url: " . $e->getMessage() . "\n";
        exit(1);
    }
} else {
    echo "  ℹ Колонка `photo_url` в `base_photo_baraholka` уже существует, пропуск.\n";
}

echo "\n✅ Миграция 21 успешно завершена!\n";
