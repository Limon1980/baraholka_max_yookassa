-- Таблица журнала автомодерации комментариев в канале MAX
CREATE TABLE IF NOT EXISTS `comments_moderation_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `chat_id` VARCHAR(64) NOT NULL COMMENT 'ID чата/ветки комментариев в MAX',
    `message_id` VARCHAR(64) NOT NULL COMMENT 'ID удаленного сообщения (mid)',
    `user_id` VARCHAR(64) NOT NULL COMMENT 'MAX User ID автора комментария',
    `user_name` VARCHAR(255) DEFAULT NULL COMMENT 'Имя пользователя',
    `username` VARCHAR(255) DEFAULT NULL COMMENT 'Никнейм пользователя (@username)',
    `message_text` TEXT NOT NULL COMMENT 'Исходный текст удаленного сообщения',
    `matched_word` VARCHAR(255) NOT NULL COMMENT 'Обнаруженное стоп-слово / триггер',
    `category` VARCHAR(64) NOT NULL DEFAULT 'blacklist' COMMENT 'Категория нарушения',
    `deleted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Дата и время удаления',
    INDEX `idx_chat_user` (`chat_id`, `user_id`),
    INDEX `idx_deleted_at` (`deleted_at`),
    INDEX `idx_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
