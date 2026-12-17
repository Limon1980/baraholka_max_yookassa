-- Схема отдельной базы данных для бота доски объявлений в мессенджере MAX
-- Кодировка utf8mb4 с поддержкой emoji и расширенных символов

CREATE DATABASE IF NOT EXISTS `max_bd_baraholka` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `max_bd_baraholka`;

-- 1. Таблица объявлений
CREATE TABLE IF NOT EXISTS `base_baraholka` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `chat_id` VARCHAR(64) NOT NULL COMMENT 'ID пользователя в мессенджере MAX',
    `source_type` VARCHAR(32) NOT NULL DEFAULT 'bot' COMMENT 'Источник объявления: bot, parser',
    `source_channel` VARCHAR(128) DEFAULT NULL COMMENT 'ID или username донорского канала',
    `source_message_id` VARCHAR(128) DEFAULT NULL COMMENT 'ID сообщения в донорском канале',
    `username` VARCHAR(255) DEFAULT NULL COMMENT 'Никнейм пользователя в MAX',
    `firstname` VARCHAR(255) DEFAULT NULL COMMENT 'Имя пользователя',
    `lastname` VARCHAR(255) DEFAULT NULL COMMENT 'Фамилия пользователя',
    `phone` VARCHAR(32) DEFAULT NULL COMMENT 'Контактный телефон (+7...)',
    `text` TEXT NOT NULL COMMENT 'Текст объявления',
    `moder` TINYINT NOT NULL DEFAULT 0 COMMENT '0 - черновик / на модерации, 1 - одобрено, 2 - отклонено',
    `post` TINYINT NOT NULL DEFAULT 0 COMMENT '0 - не опубликовано, 1 - опубликовано в канале',
    `channel_message_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID сообщения поста в канале MAX',
    `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Дата создания объявления',
    `published_at` DATETIME DEFAULT NULL COMMENT 'Дата и время публикации в канале MAX',
    `pay_type` VARCHAR(32) NOT NULL DEFAULT 'free' COMMENT 'Тариф: free, vip, top',
    `pay_comment` VARCHAR(255) DEFAULT NULL,
    `pay_status` TINYINT NOT NULL DEFAULT 0 COMMENT '0 - не оплачено, 1 - оплачено',
    `ai_verdict` VARCHAR(32) DEFAULT NULL COMMENT 'free, commercial, banned, error',
    `ai_comment` VARCHAR(512) DEFAULT NULL COMMENT 'Пояснение ИИ к вердикту',
    `ai_confidence` FLOAT DEFAULT NULL COMMENT 'Уверенность модели 0.0 - 1.0',
    `yookassa_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа в ЮKassa',
    `yookassa_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты',
    `pin_duration_hours` INT DEFAULT NULL COMMENT 'Длительность закрепа в часах (6, 12, 24)',
    `pin_price` DECIMAL(10,2) DEFAULT NULL COMMENT 'Стоимость закрепа в рублях',
    `pin_status` ENUM('none', 'pending_payment', 'paid', 'active', 'expired', 'cancelled') NOT NULL DEFAULT 'none' COMMENT 'Статус закрепа в канале',
    `pin_reserved_at` DATETIME DEFAULT NULL COMMENT 'Время брони слота закрепа (таймаут оплаты 15 минут)',
    `pin_until` DATETIME DEFAULT NULL COMMENT 'Время окончания закрепа в топе канала',
    `pinned_at` DATETIME DEFAULT NULL COMMENT 'Время фактической публикации и закрепа',
    `pinned_message_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID закрепленного сообщения mid в MAX',
    `mcp_payment_id` VARCHAR(64) DEFAULT NULL COMMENT 'ID платежа ЮKassa, созданного через MCP',
    `mcp_payment_url` VARCHAR(512) DEFAULT NULL COMMENT 'Ссылка на страницу оплаты из MCP',
    INDEX `idx_chat_id` (`chat_id`),
    INDEX `idx_moder` (`moder`),
    INDEX `idx_post` (`post`),
    INDEX `idx_date` (`date`),
    INDEX `idx_ai_verdict` (`ai_verdict`),
    INDEX `idx_yookassa_payment` (`yookassa_payment_id`),
    INDEX `idx_pin_status` (`pin_status`),
    INDEX `idx_pin_reserved` (`pin_reserved_at`),
    INDEX `idx_pin_until` (`pin_until`),
    INDEX `idx_mcp_payment` (`mcp_payment_id`),
    UNIQUE KEY `uniq_source_msg` (`source_channel`, `source_message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Буфер пользователей и состояний (Реестр аудитории для рассылок + FSM)
CREATE TABLE IF NOT EXISTS `bufer_baraholka_bot` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `chat_id` VARCHAR(64) NOT NULL UNIQUE COMMENT 'ID пользователя в MAX',
    `name` VARCHAR(255) DEFAULT NULL COMMENT 'Имя пользователя в MAX',
    `username` VARCHAR(255) DEFAULT NULL COMMENT 'Никнейм пользователя в MAX',
    `phone` VARCHAR(32) DEFAULT NULL COMMENT 'Контактный телефон (если указан в объявлениях)',
    `comand` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Текущее состояние мастера (/adds, /stepone, /addphoto)',
    `status` INT NOT NULL DEFAULT 1,
    `is_active` TINYINT NOT NULL DEFAULT 1 COMMENT 'Флаг активности пользователя для рассылок (1 - активен, 0 - заблокировал бота)',
    `last_referral_prompt_date` DATE DEFAULT NULL COMMENT 'Дата последней отправки реферальной просьбы (Europe/Moscow)',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Дата первого контакта с ботом',
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_bufer_active` (`is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Фотографии к объявлениям
CREATE TABLE IF NOT EXISTS `base_photo_baraholka` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_base` INT NOT NULL COMMENT 'ID объявления из base_baraholka',
    `photo_id` VARCHAR(512) NOT NULL COMMENT 'Token медиа в MAX API или URL файла',
    `photo_url` VARCHAR(1024) DEFAULT NULL COMMENT 'Прямой URL файла в облаке MAX для Vision LLM',
    `caption` VARCHAR(255) DEFAULT '' COMMENT 'Подпись к фото',
    INDEX `idx_id_base` (`id_base`),
    CONSTRAINT `fk_photo_base` FOREIGN KEY (`id_base`) REFERENCES `base_baraholka` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Привязка сообщений бота и админки (для модерации и редактирования)
CREATE TABLE IF NOT EXISTS `max_bot_messages` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_id` INT NOT NULL COMMENT 'ID объявления из base_baraholka',
    `message_id` VARCHAR(64) NOT NULL COMMENT 'ID сообщения в MAX API',
    `command` VARCHAR(64) NOT NULL COMMENT 'Тип сообщения (admin_moderation, user_preview и т.д.)',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_post_cmd` (`post_id`, `command`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Журнал массовых рассылок (Broadcast)
CREATE TABLE IF NOT EXISTS `broadcast_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `start_time` DATETIME DEFAULT NULL COMMENT 'Время старта отправки',
    `end_time` DATETIME DEFAULT NULL COMMENT 'Время завершения отправки',
    `message` TEXT NOT NULL COMMENT 'Текст сообщения рассылки',
    `media_type` ENUM('none', 'image', 'video') NOT NULL DEFAULT 'none' COMMENT 'Тип прикрепленного медиа',
    `media_token` VARCHAR(512) DEFAULT '' COMMENT 'Токен фото или видео в MAX API',
    `img` VARCHAR(512) DEFAULT '' COMMENT 'Для обратной совместимости',
    `status` ENUM('draft', 'ready', 'running', 'completed', 'cancelled') NOT NULL DEFAULT 'draft' COMMENT 'Статус рассылки',
    `total_count` INT NOT NULL DEFAULT 0 COMMENT 'Число адресатов на старте',
    `success_count` INT NOT NULL DEFAULT 0,
    `fail_count` INT NOT NULL DEFAULT 0,
    `error` TEXT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_broadcast_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Очередь отложенных публикаций (Cron 15 минут)
CREATE TABLE IF NOT EXISTS `list_message` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_id` INT NOT NULL COMMENT 'ID объявления из base_baraholka',
    `date` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Дата добавления в очередь',
    INDEX `idx_post_id` (`post_id`),
    CONSTRAINT `fk_list_message_post` FOREIGN KEY (`post_id`) REFERENCES `base_baraholka` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Активные сессии диалога админа с пользователем (инкогнито)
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

-- 8. Журнал сообщений диалогов инкогнито (аудит)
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

-- 9. Журнал автомодерации комментариев в канале MAX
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



