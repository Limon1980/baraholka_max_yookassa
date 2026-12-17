# YooKassa MCP Classifieds Agent

Автономный ИИ-агент модерации и монетизации доски объявлений в мессенджере **MAX** на базе официального **Model Context Protocol (MCP) ЮKassa** (`https://mcp.yookassa.ru`), мультимодального **OpenRouter Vision** и эквайринга **ЮKassa** (банковские карты, включая тестовые карты sandbox-магазина, СБП, ЮMoney и др.).

---

## Бизнес-задача, ценность и ключевые метрики

| Проблема классической доски объявлений | Решение в проекте | Эффект / Метрики |
|---|---|---|
| Ручная модерация коммерческих постов и медиа перегружает администратора | Мультимодальный ИИ-агент (`AiModerator`) проверяет текст и **все фото** (Multi-image Vision + Base64 fallback) | Решение за **1–2 сек**, автоматическое разделение `free` / `commercial` / `banned` |
| Сложно монетизировать доску без спама платными постами в ленте | Продажа **одного закреплённого топ-места** в канале на **6 ч (100 ₽), 12 ч (180 ₽), 24 ч (300 ₽)** через `create_payment` ЮKassa MCP | Чистая лента, оплата картой / СБП / ЮMoney без принудительных ограничений методов, высокий ARPU |
| Гонка запросов (Race Condition) и дубли счетов при одновременных кликах | Атомарная блокировка `pin_checking`, 15-минутная бронь слота (`pin_reserved_at`) и Loading State (мгновенное скрытие кнопок) | **0 двойных счетов**, автоматическое освобождение слота при таймауте |
| Сложно доказать жюри и аудиторам реальную работу ИИ-агента и MCP | Подсистема прозрачной трассировки [`McpDemoTracer`](classes/McpDemoTracer.php) (`logs/mcp_demo_trace.jsonl`) + живая карточка админу | Полная верификация 5 шагов JSON-RPC 2.0 с маскированием секретов `***MASKED***` |

---

## Архитектура и поток взаимодействия

```text
+-------------------+         +-------------------------+         +---------------------------+
|                   | Webhook |                         | Vision  |                           |
|   MAX Bot User    | <-----> |    PHP Orchestrator     | <-----> | OpenRouter Vision (LLM)   |
| (MAX Messenger)   |   API   | (bot_handler.php / FSM) |  Tools  | (Text + Multi-Image +     |
|                   |         |                         |         |  MCP tool_calls)          |
+-------------------+         +------------+------------+         +-------------+-------------+
                                           |                                    |
                                           | JSON-RPC 2.0                       | tool_call:
                                           | tools/list & tools/call            | create_payment
                                           v                                    |
                              +------------+------------+                       |
                              |     ЮKassa MCP Server   | <---------------------+
                              | https://mcp.yookassa.ru |
                              +------------+------------+
                                           |
                                           | confirmation_url (ЮKassa)
                                           v
                              +------------+------------+
                              |  MySQL + McpDemoTracer  |
                              |(max_bd_baraholka+JSONL)|
                              +-------------------------+
```

### Приоритет транспорта ЮKassa MCP и режимы оплаты
* По умолчанию в `config.sample.php` задан **`PIN_PAYMENT_TRANSPORT = 'mcp'`**: после решения LLM о безопасности объявления счёт создаётся нативно через `YooKassaMcpClient::callTool('create_payment', ...)` к `https://mcp.yookassa.ru`.
* При указании **`PIN_PAYMENT_TRANSPORT = 'rest_sbp'`** (опциональный режим) используется прямой REST-шлюз `YooKassaClient`; также он служит резервным fallback при сетевом сбое MCP.
* По умолчанию **`YOOKASSA_FORCE_SBP = false`**: способ оплаты не ограничивается только СБП, поэтому на странице оплаты ЮKassa доступны все подключённые методы — включая **оплату тестовой банковской картой в тестовом магазине ЮKassa** (`YOOKASSA_TEST_MODE = true`). При необходимости в боевом магазине можно включить `YOOKASSA_FORCE_SBP = true`.

---

## Развёртывание за 5 минут

### 1. Требования
* PHP **8.1+** (`curl`, `pdo_mysql`, `json`, `mbstring`)
* MySQL **8.0+** / MariaDB **10.3+**
* HTTPS-домен для приёма Webhook от MAX и ЮKassa

### 2. База данных
```bash
mysql -u root -p < schema.sql
```
*(Для поэтапного обновления существующей БД используйте скрипты в [`migrations/`](migrations/) и [`scripts/migrate_*.php`](scripts/).)*

### 3. Конфигурация (5 ключевых констант)
Скопируйте шаблон конфигурации и словаря модерации (опционально):
```bash
cp config.sample.php config.php
cp config/moderation_words.sample.php config/moderation_words.php
```
Заполните в `config.php` 5 основных параметров:
1. `MAX_BOT_TOKEN` — токен бота в мессенджере MAX (и `MAX_CHANNEL_CHAT_ID`, `MAX_ADMIN_USER_ID`).
2. `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASS` — реквизиты MySQL (`max_bd_baraholka`).
3. `OPENROUTER_API_KEY` — ключ OpenRouter (`OPENROUTER_PIN_MODEL = 'google/gemini-3.5-flash-lite'`).
4. `YOOKASSA_MCP_TOKEN` — токен авторизации MCP-сервера ЮKassa (`https://mcp.yookassa.ru`).
5. `MAX_WEBHOOK_URL` / `YOOKASSA_WEBHOOK_URL` — публичные HTTPS-адреса вашего сервера.

### 4. Webhook и Cron
Зарегистрируйте Webhook в MAX и настройте фоновые задания:
```bash
php set_webhook.php set
```
```cron
# Очередь отложенной публикации объявлений (каждые 15 минут)
*/15 * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/list_post.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/cron.log 2>&1

# Автоматическое снятие просроченных закрепов в канале (каждые 5 минут)
*/5 * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/scripts/cron_unpin_expired.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/pins.log 2>&1

# Автопроверка ожидающих MCP-платежей (каждую минуту или с --watch раз в 5 сек. на демо)
* * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/scripts/cron_check_mcp_payments.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/pins.log 2>&1
```

### 5. Адаптация под другой мессенджер (Telegram / VK)
Ядро агента — [`YooKassaMcpClient`](classes/YooKassaMcpClient.php), [`OpenRouterClient`](classes/OpenRouterClient.php), [`AiModerator`](classes/AiModerator.php) и [`McpDemoTracer`](classes/McpDemoTracer.php) — **полностью платформо-независимо**. Для переноса на Telegram или VK достаточно заменить транспортный адаптер [`MaxApiClient`](classes/MaxApiClient.php) и роутер вебхука.

---

## Запуск и настройка ЮKassa MCP

### 1. Схема работы агента платных закрепов
1. Пользователь подаёт объявление в боте **MAX** и выбирает платный закреп в топе канала (`6 ч`, `12 ч` или `24 ч`).
2. Мультимодальная модель через **OpenRouter Vision + Tool Calling** (`OPENROUTER_PIN_MODEL`) проверяет текст и все фото объявления и при отсутствии запрещённого контента автономно формирует `tool_calls` для `create_payment`.
3. Бот через [`YooKassaMcpClient`](classes/YooKassaMcpClient.php) отправляет JSON-RPC 2.0 запрос `tools/call` на официальный MCP-сервер **`https://mcp.yookassa.ru`**.
4. **ЮKassa** возвращает платёжную ссылку (`confirmation_url`), по которой пользователь оплачивает закреп (в тестовом магазине — тестовой банковской картой; в боевом — картой, СБП, ЮMoney и др.).
5. После подтверждения оплаты (`get_payment` через MCP) объявление публикуется и закрепляется в **MAX-канале** на оплаченный срок.

### 2. Необходимые параметры в `config.php` (на базе `config.sample.php`)
```php
// === ЮKassa MCP и платные закрепы ===
const YOOKASSA_MCP_URL      = 'https://mcp.yookassa.ru';
const YOOKASSA_MCP_TOKEN    = 'YOUR_YOOKASSA_MCP_TOKEN'; // OAuth-токен MCP ЮKassa
const PIN_SLOT_ENABLED      = true;                      // Включение платных закрепов
const PIN_PAYMENT_TRANSPORT = 'mcp';                     // Транспорт создания счёта: 'mcp' (по умолчанию)

// === Модели OpenRouter ===
const OPENROUTER_MODEL      = 'google/gemini-2.5-flash-lite'; // Обычная модерация
const OPENROUTER_PIN_MODEL  = 'google/gemini-3.5-flash-lite'; // Vision + Tool Calling для закрепов

// === Режим оплаты ЮKassa ===
const YOOKASSA_TEST_MODE    = true;  // true для тестового магазина ЮKassa (оплата тестовой картой)
const YOOKASSA_FORCE_SBP    = false; // false — не ограничивать способы оплаты только СБП
```

### 3. Накат миграции БД
Для существующей базы данных `max_bd_baraholka` выполните миграцию платных закрепов и MCP:
```bash
php scripts/migrate_21.php
```

### 4. Диагностика и эксплуатация ЮKassa MCP
* `php scripts/test_mcp_debug.php` — сквозная проверка подключения к `https://mcp.yookassa.ru` и OpenRouter (`Vision + Tool Calling`).
* `php scripts/watch_mcp.php` — live-монитор трейсов `logs/mcp_demo_trace.jsonl` в консоли в реальном времени.
* `php scripts/cron_check_mcp_payments.php` — фоновая проверка оплаты MCP-платежей.
  > **Важно:** для платежей, созданных через MCP, ЮKassa не отправляет стандартный webhook магазина, поэтому используется опрос через cron раз в минуту (`* * * * *`) или режим `--watch` (опрос каждые 5 секунд) для живой демонстрации.
* `php scripts/cron_unpin_expired.php` — автоматическое снятие истёкших закрепов в канале.
* **Админ-команды в MAX:**
  * `/mcp_refresh` — принудительный живой запрос `tools/list` к `https://mcp.yookassa.ru` и обновление кэша.
  * `/mcp_trace` (или `/mcp_trace <adId>`) — вывод полной хронологии шагов MCP и LLM.
  * `/unpin` — мгновенное снятие текущего закрепа и сброс слота в БД.

---

## Проверка и демо-режим трассировки (`McpDemoTracer`)

При `MCP_DEMO_TRACE_TO_ADMIN = true` каждое оформление закрепа и проверка оплаты записываются в `logs/mcp_demo_trace.jsonl` (с маскированием токенов `***MASKED***`) и отправляются администратору в виде наглядной карточки телеметрии (как при одобрении, так и при отказе ИИ с блокировкой `create_payment`).

* **Консольная диагностика и Live-монитор MCP:**
  ```bash
  php scripts/test_mcp_debug.php
  php scripts/watch_mcp.php
  php scripts/cron_check_mcp_payments.php --watch
  ```
* **Команды администратора в чате бота:**
  * `/mcp_refresh` — принудительный живой запрос `tools/list` к `https://mcp.yookassa.ru`, замер времени ответа и обновление кэша `cache/yookassa_mcp_tools.json`.
  * `/mcp_trace` (или `/mcp_trace 2841`) — полная хронология шагов `mcp_tools_discovery` → `llm_agent_decision` → `mcp_rpc_request` → `mcp_rpc_response` → `mcp_payment_verify`.
  * `/unpin` (или `/pin_reset`) — мгновенное снятие текущего закрепа в канале и сброс слота в БД для перезапуска демо.
* **Автономные юнит-тесты (работают без `config.php` и без локальной БД):**
  ```bash
  php tests/test_yookassa_mcp.php
  php tests/test_mcp_demo_tracer.php
  php tests/test_pinned_post_service.php
  php tests/test_comments_moderation.php
  php tests/test_ai_auto_queue_free.php
  php tests/test_ai_auto_queue_commercial.php
  ```

### Авто-очередь по результатам ИИ-проверки
Для снижения нагрузки на ручную модерацию в `config.php` (см. [`config.sample.php`](config.sample.php)) доступны флаги:
* `AI_AUTO_QUEUE_FREE` (`false` по умолчанию) — автоматическое добавление в очередь публикации обычных объявлений с вердиктом `free`.
* `AI_AUTO_QUEUE_COMMERCIAL` (`false` по умолчанию) — автоматическое добавление в очередь коммерческих объявлений (`commercial`) на этапе развития доски (при `AI_MODERATION_ENABLED = false`).
* `AI_AUTO_QUEUE_MIN_CONFIDENCE` (`0.80`) — минимальный порог уверенности ИИ для авто-постановки в очередь; при `banned`, `error` или низкой уверенности объявление направляется администратору.

---

## Документация проекта

* [Архитектура системы](docs/architecture.md)
* [Развёртывание и эксплуатация](docs/deployment.md)
* [Схема базы данных](docs/database_schema.md)
* [Интеграция с MAX API](docs/max_api_guide.md)
* [Полный индекс документации и история этапов](docs/README.md)
