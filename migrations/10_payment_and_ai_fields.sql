-- Миграция 10: Поля ИИ-модерации и интеграции ЮKassa в таблицу base_baraholka
-- Файл: migrations/10_payment_and_ai_fields.sql

-- Добавление колонок ИИ-модерации и платежей ЮKassa
ALTER TABLE `base_baraholka`
    ADD COLUMN IF NOT EXISTS `ai_verdict` VARCHAR(32) DEFAULT NULL COMMENT 'free, commercial, banned, error' AFTER `pay_status`,
    ADD COLUMN IF NOT EXISTS `ai_comment` VARCHAR(512) DEFAULT NULL COMMENT 'Пояснение ИИ к вердикту' AFTER `ai_verdict`,
    ADD COLUMN IF NOT EXISTS `ai_confidence` FLOAT DEFAULT NULL COMMENT 'Уверенность модели 0.0 - 1.0' AFTER `ai_comment`,
    ADD COLUMN IF NOT EXISTS `yookassa_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа в ЮKassa' AFTER `ai_confidence`,
    ADD COLUMN IF NOT EXISTS `yookassa_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты' AFTER `yookassa_payment_id`;

-- Индексы для быстрой фильтрации и поиска по платежам
-- (Для версий MySQL без поддержки IF NOT EXISTS для индексов см. scripts/migrate_10.php)
ALTER TABLE `base_baraholka`
    ADD INDEX IF NOT EXISTS `idx_ai_verdict` (`ai_verdict`),
    ADD INDEX IF NOT EXISTS `idx_yookassa_payment` (`yookassa_payment_id`);
