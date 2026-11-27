-- Миграция 09: Расширение таблиц bufer_baraholka_bot, broadcast_log и первоначальный бэкфилл пользователей
-- Файл: migrations/09_broadcast_enhancements.sql

-- 1. Таблица bufer_baraholka_bot (Реестр пользователей бота и FSM)
CREATE TABLE IF NOT EXISTS `bufer_baraholka_bot` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `chat_id` VARCHAR(64) NOT NULL UNIQUE,
    `name` VARCHAR(255) DEFAULT NULL,
    `username` VARCHAR(255) DEFAULT NULL,
    `phone` VARCHAR(32) DEFAULT NULL,
    `comand` VARCHAR(64) NOT NULL DEFAULT '',
    `status` INT NOT NULL DEFAULT 1,
    `is_active` TINYINT NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_bufer_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Добавление колонок в bufer_baraholka_bot (если таблица уже существовала)
ALTER TABLE `bufer_baraholka_bot`
    ADD COLUMN IF NOT EXISTS `name` VARCHAR(255) DEFAULT NULL AFTER `chat_id`,
    ADD COLUMN IF NOT EXISTS `username` VARCHAR(255) DEFAULT NULL AFTER `name`,
    ADD COLUMN IF NOT EXISTS `phone` VARCHAR(32) DEFAULT NULL AFTER `username`,
    ADD COLUMN IF NOT EXISTS `is_active` TINYINT NOT NULL DEFAULT 1 AFTER `status`,
    ADD COLUMN IF NOT EXISTS `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `is_active`;

-- 2. Таблица broadcast_log (Журнал массовых рассылок)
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

-- Актуализация колонок broadcast_log (если таблица уже существовала со старой схемой)
ALTER TABLE `broadcast_log`
    MODIFY COLUMN `start_time` DATETIME DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `media_type` ENUM('none', 'image', 'video') NOT NULL DEFAULT 'none' AFTER `message`,
    ADD COLUMN IF NOT EXISTS `media_token` VARCHAR(512) DEFAULT '' AFTER `media_type`,
    ADD COLUMN IF NOT EXISTS `status` ENUM('draft', 'ready', 'running', 'completed', 'cancelled') NOT NULL DEFAULT 'draft' AFTER `img`,
    ADD COLUMN IF NOT EXISTS `total_count` INT NOT NULL DEFAULT 0 AFTER `status`,
    ADD COLUMN IF NOT EXISTS `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP AFTER `error`;

-- 3. Бэкфилл: перенос пользователей из base_baraholka в bufer_baraholka_bot (совместимо с ONLY_FULL_GROUP_BY)
INSERT INTO `bufer_baraholka_bot` (`chat_id`, `name`, `username`, `phone`, `comand`, `status`, `is_active`, `created_at`, `updated_at`)
SELECT 
    b.chat_id,
    NULLIF(TRIM(CONCAT_WS(' ', MAX(b.firstname), MAX(b.lastname))), '') AS name,
    MAX(b.username) AS username,
    MAX(b.phone) AS phone,
    '' AS comand,
    1 AS status,
    1 AS is_active,
    MIN(b.date) AS created_at,
    NOW() AS updated_at
FROM `base_baraholka` b
WHERE b.chat_id IS NOT NULL AND b.chat_id != ''
GROUP BY b.chat_id
ON DUPLICATE KEY UPDATE
    name = COALESCE(VALUES(name), bufer_baraholka_bot.name),
    username = COALESCE(VALUES(username), bufer_baraholka_bot.username),
    phone = COALESCE(VALUES(phone), bufer_baraholka_bot.phone),
    is_active = 1,
    updated_at = NOW();
