<?php
/**
 * Конфигурационный файл бота объявлений в мессенджере MAX (Пример / Sample)
 * Скопируйте этот файл в config.php и заполните актуальными значениями.
 */

// === MAX API Настройки ===
const MAX_BOT_TOKEN = 'YOUR_MAX_BOT_TOKEN_HERE';
const MAX_API_URL   = 'https://platform-api2.max.ru';
// Строгая проверка SSL (на сервере с установленными сертификатами Минцифры должно быть true)
const MAX_SSL_VERIFY = true;

// Идентификатор целевого канала в мессенджере MAX (числовой chat_id)
const MAX_CHANNEL_CHAT_ID = 0;

// Идентификатор администратора бота в мессенджере MAX (числовой user_id)
const MAX_ADMIN_USER_ID = 0;

// Публичный никнейм канала в мессенджере MAX (без символа @)
const MAX_CHANNEL_NAME = 'your_channel_name';

// Публичный никнейм бота в мессенджере MAX (без символа @)
const MAX_BOT_NAME = 'your_bot_name';

// Webhook настройки (для production)
const MAX_WEBHOOK_URL    = 'https://your-domain.example/webhook.php';
const MAX_WEBHOOK_SECRET = 'your_secret_token_here'; // 5-256 символов [a-zA-Z0-9_-]

// === Настройки подключения к отдельной базе данных MySQL бота MAX ===
const DB_HOST = 'localhost';
const DB_NAME = 'max_bd_baraholka'; // Отдельная изолированная БД под бота в MAX (см. schema.sql)
const DB_USER = 'your_db_user';
const DB_PASS = 'YOUR_DB_PASSWORD_HERE';

// Константы совместимости
const HOST     = DB_HOST;
const DB       = DB_NAME;
const USERNAME = DB_USER;
const PASSWORD = DB_PASS;

// === Пути и логирование ===
define('BOT_DIR', __DIR__ . '/');
define('LOG_DIR', __DIR__ . '/logs/');

// === ИИ-модерация (OpenRouter / Gemini Flash Lite) ===
const OPENROUTER_API_KEY        = 'YOUR_OPENROUTER_KEY';
const OPENROUTER_MODEL          = 'google/gemini-2.5-flash-lite';
const OPENROUTER_PROXY          = ''; // Опционально: 'socks5h://127.0.0.1:10800'
const OPENROUTER_MAX_RETRIES    = 2;     // Количество попыток при 429/502/503/таймаутах (1 = без повторов, 2 = до 2 попыток)
const OPENROUTER_RETRY_DELAY_MS = 1500;  // Пауза перед повтором запроса (в миллисекундах)
const AI_MODERATION_ENABLED     = false; // Блокировка/авто-оплата выключена по умолчанию
const AI_ADVISORY_MODE          = false; // Режим советника в карточке админа
const AI_AUTO_QUEUE_FREE        = false; // true — обычные объявления с вердиктом ИИ "free" сразу добавляются в очередь публикации
const AI_AUTO_QUEUE_COMMERCIAL  = false; // true — коммерческие объявления (verdict "commercial") тоже сразу добавляются в очередь (актуально на этапе развития при AI_MODERATION_ENABLED = false)
const AI_AUTO_QUEUE_MIN_CONFIDENCE = 0.80; // Минимальная уверенность ИИ (0.0 - 1.0) для авто-добавления в очередь

// === Эквайринг ЮKassa (Банковские карты / СБП / ЮMoney) ===
const YOOKASSA_ENABLED        = true;  // Включение модуля оплаты (true - включен, false - выключен)
const YOOKASSA_TEST_MODE      = true;  // true — тестовый магазин (оплата тестовой картой, СБП отключен); false — боевой магазин
const YOOKASSA_FORCE_SBP      = false; // true — ограничивать оплату только СБП (только при YOOKASSA_TEST_MODE = false); false — все доступные способы (обязательно false для тестового магазина!)
const YOOKASSA_AUTO_QUEUE     = false; // Ручной режим: после оплаты объявление идет админу, а НЕ авто-публикуется
const YOOKASSA_SHOP_ID        = 'YOUR_SHOP_ID';
const YOOKASSA_SECRET_KEY     = 'YOUR_YOOKASSA_SECRET_KEY';
const YOOKASSA_TEST_SHOP_ID   = 'YOUR_TEST_SHOP_ID';
const YOOKASSA_TEST_SECRET_KEY= 'YOUR_YOOKASSA_TEST_SECRET_KEY';
const YOOKASSA_WEBHOOK_URL    = 'https://your-domain.example/yookassa_webhook.php';
const AD_COMMERCIAL_PRICE     = 50.00; // Стоимость публикации коммерческого объявления: 50 рублей
const AD_DAILY_LIMIT          = 2;     // Суточный лимит объявлений на пользователя (0 или меньше — без ограничений)
const YOOKASSA_RECEIPT_EMAIL  = 'receipt@example.com';
const YOOKASSA_RETURN_URL     = 'https://max.ru';

// === Автомодерация комментариев канала ===
const COMMENTS_MODERATION_ENABLED      = true;  // Включение/выключение автомодерации
const MAX_COMMENTS_CHAT_ID             = '0';   // '0' или пустая строка — модерировать все ветки комментариев; либо конкретный chat_id
const COMMENTS_MODERATION_NOTIFY_ADMIN = true;  // Отправка карточки об удалении администратору в ЛС
const COMMENTS_MODERATION_DELETE_ADMIN = false; // true — проверять и удалять комментарии админа (режим тестирования); false — не трогать админа

// === ЮKassa MCP Сервер (Model Context Protocol) ===
const YOOKASSA_MCP_URL          = 'https://mcp.yookassa.ru';
const YOOKASSA_MCP_TOKEN        = 'YOUR_YOOKASSA_MCP_TOKEN'; // Токен авторизации MCP ЮKassa
const YOOKASSA_MCP_CACHE_TTL    = 86400;                     // Время жизни кэша схемы tools в секундах (24 часа)
const PIN_SLOT_ENABLED          = true;                      // Включение функционала платных закрепов

// Транспорт создания платежа за платный закреп:
// 'mcp'      — нативное создание через ЮKassa MCP tools/call (по умолчанию)
// 'rest_sbp' — опциональный форс строгого шлюза СБП через REST API YooKassaClient
const PIN_PAYMENT_TRANSPORT     = 'mcp';

// === Демо-режим (Трейсинг ЮKassa MCP и ИИ-агента) ===
// true  — отправка живой телеметрии MCP и LLM администратору в MAX при оформлении закрепа и проверке оплаты
// false — стандартный боевой режим (телеметрия админу не отправляется, трейсы пишутся только в logs/mcp_demo_trace.jsonl)
const MCP_DEMO_TRACE_TO_ADMIN   = true;

// Модель OpenRouter для мультимодальной модерации и MCP tool calling платных закрепов
const OPENROUTER_PIN_MODEL      = 'google/gemini-3.5-flash-lite';

// Тарифы платного закрепления в канале
const PIN_TARIFF_6H_PRICE       = 100.00; // Закреп на 6 часов
const PIN_TARIFF_12H_PRICE      = 180.00; // Закреп на 12 часов
const PIN_TARIFF_24H_PRICE      = 300.00; // Закреп на 24 часа

// === Парсер донорских каналов MAX ===
const PARSER_ENABLED        = false; // Включение PHP-импортера спарсенных объявлений
const PARSER_AUTO_QUEUE     = true;  // true — сразу в очередь list_message; false — на модерацию админу
const PARSER_AI_FILTER      = true;  // Проверять спарсенные посты через ИИ (отсев рекламы, новостей, запрещёнки)
const PARSER_MAX_TEXT_LEN   = 970;   // Максимальная длина текста объявления
