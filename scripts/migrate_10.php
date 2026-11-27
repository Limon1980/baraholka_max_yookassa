<?php
/**
 * scripts/migrate_10.php — Идемпотентная миграция базы данных для задачи 10:
 * 1. Добавление колонок ИИ-модерации и платежей ЮKassa в таблицу base_baraholka.
 * 2. Добавление индексов idx_ai_verdict и idx_yookassa_payment.
 *
 * Запуск на сервере: php scripts/migrate_10.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== [Миграция 10: Поля ИИ-модерации и эквайринга ЮKassa] ===\n";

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

echo "\n[1/2] Проверка и расширение полей таблицы `base_baraholka`...\n";

$columns = [
    'ai_verdict' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `ai_verdict` VARCHAR(32) DEFAULT NULL COMMENT 'free, commercial, banned, error' AFTER `pay_status`",
        'label' => 'ai_verdict (VARCHAR 32)',
    ],
    'ai_comment' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `ai_comment` VARCHAR(512) DEFAULT NULL COMMENT 'Пояснение ИИ к вердикту' AFTER `ai_verdict`",
        'label' => 'ai_comment (VARCHAR 512)',
    ],
    'ai_confidence' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `ai_confidence` FLOAT DEFAULT NULL COMMENT 'Уверенность модели 0.0 - 1.0' AFTER `ai_comment`",
        'label' => 'ai_confidence (FLOAT)',
    ],
    'yookassa_payment_id' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `yookassa_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа в ЮKassa' AFTER `ai_confidence`",
        'label' => 'yookassa_payment_id (VARCHAR 64)',
    ],
    'yookassa_payment_url' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD COLUMN `yookassa_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты' AFTER `yookassa_payment_id`",
        'label' => 'yookassa_payment_url (VARCHAR 512)',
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

echo "\n[2/2] Проверка и создание индексов...\n";

$indexes = [
    'idx_ai_verdict' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_ai_verdict` (`ai_verdict`)",
        'label' => 'idx_ai_verdict (ai_verdict)',
    ],
    'idx_yookassa_payment' => [
        'sql'   => "ALTER TABLE `base_baraholka` ADD INDEX `idx_yookassa_payment` (`yookassa_payment_id`)",
        'label' => 'idx_yookassa_payment (yookassa_payment_id)',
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

echo "\n✅ Миграция 10 успешно завершена!\n";
