-- Миграция 07: Таблицы для инкогнито-диалога администратора с пользователем через бота
USE `max_bd_baraholka`;

CREATE TABLE IF NOT EXISTS `admin_conversations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `admin_id` VARCHAR(64) NOT NULL COMMENT 'ID администратора в MAX',
    `user_id` VARCHAR(64) NOT NULL COMMENT 'ID пользователя в MAX',
    `ad_id` INT DEFAULT NULL COMMENT 'ID объявления (если диалог начат по объявлению)',
    `status` ENUM('waiting_admin_input', 'waiting_user_reply', 'active', 'closed') NOT NULL DEFAULT 'waiting_admin_input' COMMENT 'Статус сессии',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_admin_status` (`admin_id`, `status`),
    INDEX `idx_user_status` (`user_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_conversation_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `conversation_id` INT NOT NULL COMMENT 'ID диалога из admin_conversations',
    `sender_role` ENUM('admin', 'user') NOT NULL COMMENT 'Роль отправителя',
    `sender_id` VARCHAR(64) NOT NULL COMMENT 'MAX user_id отправителя',
    `message_text` TEXT NOT NULL COMMENT 'Текст сообщения',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_conv_id` (`conversation_id`),
    CONSTRAINT `fk_conv_messages` FOREIGN KEY (`conversation_id`) REFERENCES `admin_conversations` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
