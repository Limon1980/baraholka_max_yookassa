<?php
/**
 * scripts/migrate_09.php — Идемпотентная миграция базы данных для задачи 09:
 * 1. Расширение bufer_baraholka_bot (name, username, phone, is_active, created_at, updated_at).
 * 2. Расширение/актуализация broadcast_log (media_type, media_token, status, total_count, created_at).
 * 3. Бэкфилл пользователей из base_baraholka в bufer_baraholka_bot.
 *
 * Запуск на сервере: php scripts/migrate_09.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== [Миграция 09: Реестр пользователей и массовая рассылка] ===\n";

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
 * Вспомогательная функция проверки наличия колонки
 */
function columnExists(PDO $pdo, string $table, string $column): bool {
    try {
        $stmt = $pdo->prepare("SHOW COLUMNS FROM `{$table}` LIKE :col");
        $stmt->execute([':col' => $column]);
        return (bool)$stmt->fetch();
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Вспомогательная функция проверки наличия индекса
 */
function indexExists(PDO $pdo, string $table, string $indexName): bool {
    try {
        $stmt = $pdo->prepare("SHOW INDEX FROM `{$table}` WHERE Key_name = :idx");
        $stmt->execute([':idx' => $indexName]);
        return (bool)$stmt->fetch();
    } catch (Exception $e) {
        return false;
    }
}

// -----------------------------------------------------------------------------
// 1. Создание или обновление таблицы bufer_baraholka_bot
// -----------------------------------------------------------------------------
echo "\n[1/3] Проверка и обновление таблицы `bufer_baraholka_bot`...\n";
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bufer_baraholka_bot` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `chat_id` VARCHAR(64) NOT NULL UNIQUE COMMENT 'ID пользователя в MAX',
            `comand` VARCHAR(64) NOT NULL DEFAULT '',
            `status` INT NOT NULL DEFAULT 1,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    if (!columnExists($pdo, 'bufer_baraholka_bot', 'name')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD COLUMN `name` VARCHAR(255) DEFAULT NULL AFTER `chat_id`");
        echo "  + Добавлена колонка `name`\n";
    }
    if (!columnExists($pdo, 'bufer_baraholka_bot', 'username')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD COLUMN `username` VARCHAR(255) DEFAULT NULL AFTER `name`");
        echo "  + Добавлена колонка `username`\n";
    }
    if (!columnExists($pdo, 'bufer_baraholka_bot', 'phone')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD COLUMN `phone` VARCHAR(32) DEFAULT NULL AFTER `username`");
        echo "  + Добавлена колонка `phone`\n";
    }
    if (!columnExists($pdo, 'bufer_baraholka_bot', 'is_active')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD COLUMN `is_active` TINYINT NOT NULL DEFAULT 1 AFTER `status`");
        echo "  + Добавлена колонка `is_active`\n";
    }
    if (!columnExists($pdo, 'bufer_baraholka_bot', 'created_at')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD COLUMN `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`");
        echo "  + Добавлена колонка `created_at`\n";
    }
    if (!indexExists($pdo, 'bufer_baraholka_bot', 'idx_bufer_active')) {
        $pdo->exec("ALTER TABLE `bufer_baraholka_bot` ADD INDEX `idx_bufer_active` (`is_active`)");
        echo "  + Создан индекс `idx_bufer_active`\n";
    }

    echo "✅ Таблица `bufer_baraholka_bot` актуализирована.\n";
} catch (Exception $e) {
    echo "❌ Ошибка при обновлении bufer_baraholka_bot: " . $e->getMessage() . "\n";
    exit(1);
}

// -----------------------------------------------------------------------------
// 2. Создание или обновление таблицы broadcast_log
// -----------------------------------------------------------------------------
echo "\n[2/3] Проверка и обновление таблицы `broadcast_log`...\n";
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `broadcast_log` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `start_time` DATETIME DEFAULT NULL,
            `end_time` DATETIME DEFAULT NULL,
            `message` TEXT NOT NULL,
            `media_type` ENUM('none', 'image', 'video') NOT NULL DEFAULT 'none',
            `media_token` VARCHAR(512) DEFAULT '',
            `img` VARCHAR(512) DEFAULT '',
            `status` ENUM('draft', 'ready', 'running', 'completed', 'cancelled') NOT NULL DEFAULT 'draft',
            `total_count` INT NOT NULL DEFAULT 0,
            `success_count` INT NOT NULL DEFAULT 0,
            `fail_count` INT NOT NULL DEFAULT 0,
            `error` TEXT DEFAULT NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX `idx_broadcast_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Гарантируем, что start_time может принимать значение NULL (для черновиков)
    try {
        $pdo->exec("ALTER TABLE `broadcast_log` MODIFY COLUMN `start_time` DATETIME DEFAULT NULL");
        echo "  + Колонка `start_time` сделана nullable (DEFAULT NULL)\n";
    } catch (Exception $e) {
        // Игнорируем, если уже настроено
    }

    // Если таблица уже существовала в более старом варианте, дополняем колонки
    if (!columnExists($pdo, 'broadcast_log', 'media_type')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD COLUMN `media_type` ENUM('none', 'image', 'video') NOT NULL DEFAULT 'none' AFTER `message`");
        echo "  + Добавлена колонка `media_type`\n";
    }
    if (!columnExists($pdo, 'broadcast_log', 'media_token')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD COLUMN `media_token` VARCHAR(512) DEFAULT '' AFTER `media_type`");
        echo "  + Добавлена колонка `media_token`\n";
    }
    if (!columnExists($pdo, 'broadcast_log', 'status')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD COLUMN `status` ENUM('draft', 'ready', 'running', 'completed', 'cancelled') NOT NULL DEFAULT 'draft' AFTER `img`");
        echo "  + Добавлена колонка `status`\n";
    } else {
        // Проверяем / обновляем тип колонки status
        $pdo->exec("ALTER TABLE `broadcast_log` MODIFY COLUMN `status` ENUM('draft', 'ready', 'running', 'completed', 'cancelled') NOT NULL DEFAULT 'draft'");
    }
    if (!columnExists($pdo, 'broadcast_log', 'total_count')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD COLUMN `total_count` INT NOT NULL DEFAULT 0 AFTER `status`");
        echo "  + Добавлена колонка `total_count`\n";
    }
    if (!columnExists($pdo, 'broadcast_log', 'created_at')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD COLUMN `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `error`");
        echo "  + Добавлена колонка `created_at`\n";
    }
    if (!indexExists($pdo, 'broadcast_log', 'idx_broadcast_status')) {
        $pdo->exec("ALTER TABLE `broadcast_log` ADD INDEX `idx_broadcast_status` (`status`)");
        echo "  + Создан индекс `idx_broadcast_status`\n";
    }

    echo "✅ Таблица `broadcast_log` актуализирована.\n";
} catch (Exception $e) {
    echo "❌ Ошибка при обновлении broadcast_log: " . $e->getMessage() . "\n";
    exit(1);
}

// -----------------------------------------------------------------------------
// 3. Бэкфилл: перенос пользователей из base_baraholka в bufer_baraholka_bot
// -----------------------------------------------------------------------------
echo "\n[3/3] Запуск бэкфилла пользователей из `base_baraholka`...\n";
try {
    $beforeCountStmt = $pdo->query("SELECT COUNT(*) FROM `bufer_baraholka_bot`");
    $beforeCount = (int)$beforeCountStmt->fetchColumn();

    $backfillSql = "
        INSERT INTO `bufer_baraholka_bot` (`chat_id`, `name`, `username`, `phone`, `comand`, `status`, `is_active`, `created_at`, `updated_at`)
        SELECT 
            b.chat_id,
            NULLIF(TRIM(CONCAT_WS(' ', MAX(b.firstname), MAX(b.lastname))), '') AS name,
            MAX(b.username) AS username,
            MAX(b.phone) AS phone,
            '',
            1,
            1,
            MIN(b.date),
            NOW()
        FROM `base_baraholka` b
        WHERE b.chat_id IS NOT NULL AND b.chat_id != ''
        GROUP BY b.chat_id
        ON DUPLICATE KEY UPDATE
            name = COALESCE(VALUES(name), bufer_baraholka_bot.name),
            username = COALESCE(VALUES(username), bufer_baraholka_bot.username),
            phone = COALESCE(VALUES(phone), bufer_baraholka_bot.phone),
            is_active = 1,
            updated_at = NOW()
    ";

    $affected = $pdo->exec($backfillSql);

    $afterCountStmt = $pdo->query("SELECT COUNT(*) FROM `bufer_baraholka_bot`");
    $afterCount = (int)$afterCountStmt->fetchColumn();

    $activeCountStmt = $pdo->query("SELECT COUNT(*) FROM `bufer_baraholka_bot` WHERE is_active = 1");
    $activeCount = (int)$activeCountStmt->fetchColumn();

    echo "✅ Бэкфилл успешно завершен!\n";
    echo "  - Записей до бэкфилла: {$beforeCount}\n";
    echo "  - Записей после бэкфилла: {$afterCount}\n";
    echo "  - Новых пользователей добавлено: " . ($afterCount - $beforeCount) . "\n";
    echo "  - Всего активных пользователей (для рассылок): {$activeCount}\n";
} catch (Exception $e) {
    echo "⚠️ Предупреждение бэкфилла: " . $e->getMessage() . "\n";
    echo "(Возможно, таблица base_baraholka еще пуста или не содержит данных).\n";
}

echo "\n🎉 [Миграция 09 успешно применена!]\n";
