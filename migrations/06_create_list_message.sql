-- Миграция задачи 06: создание таблицы очереди публикаций list_message и поля published_at
-- Запуск на сервере через phpMyAdmin или CLI MySQL:
-- mysql -u USER -p max_bd_baraholka < migrations/06_create_list_message.sql

-- 1. Добавление колонки published_at в base_baraholka (для фиксации времени публикации)
ALTER TABLE `base_baraholka` ADD COLUMN IF NOT EXISTS `published_at` DATETIME DEFAULT NULL AFTER `date`;

-- 2. Создание таблицы очереди отложенных публикаций list_message
CREATE TABLE IF NOT EXISTS `list_message` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_id` INT NOT NULL COMMENT 'ID объявления из base_baraholka',
    `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Дата добавления в очередь',
    INDEX `idx_post_id` (`post_id`),
    CONSTRAINT `fk_list_message_post` FOREIGN KEY (`post_id`) REFERENCES `base_baraholka` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
