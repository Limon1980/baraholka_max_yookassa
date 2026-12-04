-- Миграция задачи 21: Платные закрепы через ЮKassa MCP и OpenRouter Vision
-- Файл: migrations/21_pinned_posts_and_mcp.sql
-- Рекомендуемый способ наката на сервере: php scripts/migrate_21.php
USE `max_bd_baraholka`;

-- 1. Расширение таблицы объявлений base_baraholka
ALTER TABLE `base_baraholka`
    ADD `pin_duration_hours` INT DEFAULT NULL COMMENT 'Длительность закрепа в часах (6, 12, 24)',
    ADD `pin_price` DECIMAL(10,2) DEFAULT NULL COMMENT 'Стоимость закрепа в рублях',
    ADD `pin_status` ENUM('none', 'pending_payment', 'paid', 'active', 'expired', 'cancelled') NOT NULL DEFAULT 'none' COMMENT 'Статус закрепа в канале',
    ADD `pin_reserved_at` DATETIME DEFAULT NULL COMMENT 'Время брони слота закрепа (таймаут оплаты 15 минут)',
    ADD `pin_until` DATETIME DEFAULT NULL COMMENT 'Время окончания закрепа в топе канала',
    ADD `pinned_at` DATETIME DEFAULT NULL COMMENT 'Время фактической публикации и закрепа',
    ADD `pinned_message_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID закрепленного сообщения mid в MAX',
    ADD `mcp_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа ЮKassa, созданного через MCP',
    ADD `mcp_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты из MCP';

-- 2. Индексы для быстрой выборки слотов, броней и крона
ALTER TABLE `base_baraholka`
    ADD INDEX `idx_pin_status` (`pin_status`),
    ADD INDEX `idx_pin_reserved` (`pin_reserved_at`),
    ADD INDEX `idx_pin_until` (`pin_until`),
    ADD INDEX `idx_mcp_payment` (`mcp_payment_id`);

-- 3. Сохранение URL фото для передачи в OpenRouter Vision
ALTER TABLE `base_photo_baraholka`
    ADD `photo_url` VARCHAR(1024) DEFAULT NULL COMMENT 'Прямой URL файла в облаке MAX для Vision LLM';
