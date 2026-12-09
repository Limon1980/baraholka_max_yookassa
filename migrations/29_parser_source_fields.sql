-- Миграция 29: Поля источника для объявлений из парсера донорских каналов MAX
ALTER TABLE `base_baraholka`
    ADD COLUMN `source_type` VARCHAR(32) NOT NULL DEFAULT 'bot' COMMENT 'Источник объявления: bot, parser' AFTER `chat_id`,
    ADD COLUMN `source_channel` VARCHAR(128) DEFAULT NULL COMMENT 'ID или username донорского канала' AFTER `source_type`,
    ADD COLUMN `source_message_id` VARCHAR(128) DEFAULT NULL COMMENT 'ID сообщения в донорском канале' AFTER `source_channel`,
    ADD UNIQUE KEY `uniq_source_msg` (`source_channel`, `source_message_id`);
