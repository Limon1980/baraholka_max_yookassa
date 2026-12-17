# 🚀 Развертывание и эксплуатация на сервере

Пошаговое руководство по установке, первичной настройке, привязке канала, администрированию и мониторингу бота на сервере Linux (Ubuntu).

---

## 1. Системные требования

* **Операционная система:** Ubuntu 20.04 / 22.04 / 24.04 LTS
* **Веб-сервер:** Apache 2.4 с модулем PHP (`libapache2-mod-php`) или Nginx + PHP-FPM
* **PHP:** Версия 8.1 или выше
* **Расширения PHP:** `php-curl`, `php-pdo`, `php-mysql`, `php-json`, `php-mbstring`
* **СУБД:** MariaDB 10.3+ или MySQL 8.0+
* **SSL-сертификаты:**
  * Входящие Webhook: HTTPS с валидным сертификатом (Let's Encrypt / Certbot).
  * Исходящие запросы к MAX API: установленные корневые сертификаты Национального УЦ Минцифры РФ.

---

## 2. Развертывание и рабочий процесс Git

Разработка ведется на локальной машине с последующей доставкой кода на рабочий сервер:

1. **Локально (машина разработчика):**
   ```bash
   # Проверка синтаксиса перед коммитом
   php -l bot_handler.php
   php -l classes/Db.php
   php -l classes/MaxApiClient.php

   # Фиксация и отправка изменений
   git add .
   git commit -m "feat: пошаговый мастер и модерация"
   git push origin main
   ```

2. **На боевом сервере:**
   ```bash
   cd /var/www/html/yookassa-mcp-classifieds-agent
   git pull origin main
   ```

---

## 3. Настройка отдельной базы данных MySQL (`schema.sql`)

Бот работает с изолированной базой данных `max_bd_baraholka`:

```bash
# При первичной установке чистой базы:
mysql -u root -p < schema.sql

# При обновлении уже существующей рабочей базы данных на сервере:
# Задача 06 (очередь публикаций list_message):
mysql -u root -p max_bd_baraholka < migrations/06_create_list_message.sql

# Задача 07 (инкогнито-диалог администратора):
mysql -u root -p max_bd_baraholka < migrations/07_create_admin_conversations.sql

# Задача 09 (реестр пользователей и массовые рассылки):
php scripts/migrate_09.php
# Или прямой импорт: mysql -u root -p max_bd_baraholka < migrations/09_broadcast_enhancements.sql

# Задача 21 (платные закрепы и ЮKassa MCP):
php scripts/migrate_21.php

# Задача 29 (поля источника для парсера донорских каналов MAX):
php scripts/migrate_29.php
# Или прямой импорт: mysql -u root -p max_bd_baraholka < migrations/29_parser_source_fields.sql
```

Скрипт автоматически создаст базу `max_bd_baraholka` и все необходимые таблицы (`base_baraholka`, `bufer_baraholka_bot`, `base_photo_baraholka`, `max_bot_messages`, `broadcast_log`, `list_message`, `admin_conversations`, `admin_conversation_messages`).

---

## 4. Конфигурация проекта (`config.php`)

Создайте рабочий конфигурационный файл из шаблона:
```bash
cp config.sample.php config.php
```

Пример заполнения `config.php`:
```php
<?php
// === MAX API Настройки ===
const MAX_BOT_TOKEN = '0194...ваш_боевой_токен_бота...';
const MAX_API_URL   = 'https://platform-api2.max.ru';
const MAX_SSL_VERIFY = true; // Строгая проверка TLS Минцифры

// === Идентификаторы канала и администратора ===
const MAX_CHANNEL_CHAT_ID = -10000000000000; // Chat ID целевого канала
const MAX_ADMIN_USER_ID   = 100000001;       // Числовой User ID администратора в MAX

// === Webhook настройки ===
const MAX_WEBHOOK_URL     = 'https://your-domain.example/webhook.php';
const MAX_WEBHOOK_SECRET  = 'your_secret_hash_here';

// === Подключение к базе данных max_bd_baraholka ===
const DB_HOST = 'localhost';
const DB_NAME = 'max_bd_baraholka';
const DB_USER = 'your_db_user';
const DB_PASS = 'YOUR_DB_PASSWORD_HERE';

// Константы совместимости
const HOST     = DB_HOST;
const DB       = DB_NAME;
const USERNAME = DB_USER;
const PASSWORD = DB_PASS;

define('BOT_DIR', __DIR__ . '/');
define('LOG_DIR', __DIR__ . '/logs/');
```

---

## 5. Определение ID администратора и канала

### 5.1. Как узнать свой `MAX_ADMIN_USER_ID`
1. Напишите боту в личные сообщения команду `/id` или `/myid`.
2. Бот ответит сообщением с вашим числовым идентификатором (например: `🆔 Ваш уникальный идентификатор в MAX: 123456789`).
3. Скопируйте это число в константу `MAX_ADMIN_USER_ID` в `config.php`.

### 5.2. Как подключить канал и узнать `MAX_CHANNEL_CHAT_ID`
1. Зайдите в целевой канал барахолки в мессенджере MAX.
2. Добавьте бота в администраторы канала с правом публикации сообщений.
3. Мессенджер MAX отправит вебхук `bot_added` или `bot_admin_permissions_changed`.
4. Бот зафиксирует событие в консоли и в лог-файле `logs/channel_detect.log`:
   ```
   [BOT_ADDED] Бот зафиксирован в канал! ID канала/чата: -10000000000000 (админ: Да)
   ```
5. Скопируйте полученный числовой ID (с минусом, если он отрицательный) в константу `MAX_CHANNEL_CHAT_ID` в `config.php`.

---

## 6. Настройка прав доступа к файлам

Серверный процесс (`www-data`) должен иметь права на запись в каталог логов `logs/`:

```bash
mkdir -p logs
chown -R www-data:www-data logs/
chmod -R 775 logs/
```

---

## 7. Управление Webhook через консоль (`set_webhook.php`)

Утилита командной строки `set_webhook.php` управляет подписками и меню команд бота:

| Команда | Действие |
|---|---|
| `php set_webhook.php me` | Проверить авторизацию бота, валидность токена и имя |
| `php set_webhook.php info` | Показать текущий зарегистрированный Webhook URL и типы событий |
| `php set_webhook.php set` | Зарегистрировать Webhook URL из `config.php` на серверах MAX |
| `php set_webhook.php set <URL>` | Зарегистрировать произвольный Webhook URL |
| `php set_webhook.php delete` | Удалить текущую подписку на вебхук |
| `php set_webhook.php commands` | Зарегистрировать список команд бота в интерфейсе мессенджера (`/start`, `/help`) |

---

## 8. Диагностика и мониторинг

### 8.1. Встроенная диагностика (`/debug`)
В любой момент отправьте боту в ЛС команду `/debug` или `/status`. Бот вернет:
* Статус подключения к MySQL (хост, имя базы данных, текст ошибки драйвера PDO при сбое).
* Ваш User ID.
* Настроенные в конфиге Admin ID и Channel ID.
* Текущую команду пользователя в FSM (`/adds`, `/stepone`, `/addphoto` или `нет`).
* ID активного черновика объявления.
* Количество поданных за сегодня объявлений (проверка суточного лимита).

### 8.2. Журналы сервера (`logs/`)
* **`logs/webhook.log`** — Все входящие «сырые» JSON-пакеты событий от MAX API.
* **`logs/bot.log`** — Операционные сообщения обработчика (входящие команды, нажатия callback-кнопок).
* **`logs/errors.log`** — Ошибки логики, отсутствие обязательных ID администратора/канала, сбои запросов.
* **`logs/channel_detect.log`** — Лог событий подключения бота к каналам и чатам с их ID.
* **`logs/db_errors.log`** — Ошибки выполнения SQL-запросов и подключения к MySQL.
* **`logs/cron.log`** — Лог работы периодической публикации по Cron (`list_post.php`).
* **`logs/pins.log`** — Журнал автоматического снятия истекших закрепов в канале (`scripts/cron_unpin_expired.php`).

Для просмотра логов в реальном времени:
```bash
tail -f logs/webhook.log
tail -f logs/bot.log
tail -f logs/errors.log
tail -f logs/pins.log
```

---

## 9. Настройка планировщика Cron (публикация и автоснятие закрепов)

### 9.1. Публикация объявлений из очереди (каждые 15 минут)
Для отложенной публикации объявлений каждые 15 минут добавьте задание в crontab пользователя на сервере:

```bash
crontab -e
```

Добавьте строку:
```bash
*/15 * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/list_post.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/cron.log 2>&1
```
*(путь к директории проекта и бинарнику php скорректируйте под вашу конфигурацию сервера)*.
Скрипт защищен от наложения lock-файлом в директории `locks/cron_queue.lock`.

### 9.2. Автоматическое снятие просроченных закрепов в канале (каждые 5 минут)
Для своевременного снятия закрепления постов в топе канала по истечении оплаченного времени (6, 12 или 24 часа) добавьте вызов `scripts/cron_unpin_expired.php`:

```bash
*/5 * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/scripts/cron_unpin_expired.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/pins.log 2>&1
```
Скрипт находит записи с `pin_status = 'active' AND pin_until <= NOW()`, вызывает метод MAX API `DELETE /chats/{chatId}/pin`, переводит статус в `expired` и отправляет автору вежливое уведомление в MAX.

### 9.3. Проверка оплаты MCP-платежей (каждую минуту)
Для платежей, созданных через ЮKassa MCP, стандартный webhook магазина не отправляется. Чтобы статус оплаты подтягивался автоматически без ручного нажатия кнопки, добавьте в `crontab` запуск `scripts/cron_check_mcp_payments.php`:

```bash
* * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/scripts/cron_check_mcp_payments.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/pins.log 2>&1
```
*(Для живой демонстрации на сцене используйте режим `--watch`, который опрашивает `get_payment` каждые 5 секунд.)*

## 10. Эксплуатация массовых рассылок (Broadcast)

### 10.1. Жизненный цикл рассылки через чат
1. **Создание:** Администратор отправляет боту команду `/broadcast` (или `/boradcast`).
2. **Ввод текста:** Бот запрашивает текст сообщения (поддерживаются HTML-теги `<b>`, `<i>`, `<a>`, `<code>`).
3. **Медиавложение:** Администратор прикрепляет **одно фото** или **одно видео** через скрепку, либо отправляет `/skip` (или нажимает кнопку `[ ⏭ Без медиа ]`).
4. **Предпросмотр:** Бот отправляет точную копию сообщения и служебную карточку с количеством активных адресатов и кнопками запуска/отмены.
5. **Запуск:** Администратор отправляет `/startbroadcast{id}` или нажимает кнопку `[ 🚀 Запустить рассылку ]`.
6. **Аварийная остановка (Kill-switch):** В любой момент (даже во время отправки) можно отправить `/stopbroadcast` или `/cancelbroadcast` — фоновый процесс штатно остановится.

### 10.2. Фоновый CLI-раннер (`scripts/broadcast_runner.php`)
Рассылка выполняется в фоновом режиме через CLI:
```bash
# Ручной запуск (например, для отладки с выводом в консоль):
php scripts/broadcast_runner.php <ID_РАССЫЛКИ>
```
* **Троттлинг:** Задержка 50 мс (~18–20 сообщений/сек), предотвращающая ошибки HTTP 429 при общем лимите MAX API 30 RPS.
* **Автоматическая гигиена базы:** Пользователи, заблокировавшие бота, автоматически помечаются `is_active = 0`.
* **Логирование:** 
  - `logs/broadcast.log` — общая история стартов и остановок.
  - `logs/broadcast_{id}.log` — подробный вывод каждого запущенного процесса.

### 10.3. Тестовый режим рассылки
Для безопасной проверки перед массовой отправкой:
* **Вариант А:** Раскомментировать тестовый массив в [`scripts/broadcast_runner.php`](../scripts/broadcast_runner.php):
  ```php
  $users = [
      ['chat_id' => 100000001, 'name' => 'Admin Test'],
      ['chat_id' => 100000002, 'name' => 'User Test'],
  ];
  ```
* **Вариант Б:** В phpMyAdmin временно оставить активными только нужные чаты:
  ```sql
  UPDATE `bufer_baraholka_bot` SET `is_active` = 0 WHERE `chat_id` NOT IN ('100000001', '100000002');
  ```

---

## 11. Эксплуатация ИИ-модерации и эквайринга ЮKassa

### 11.1. Настройка окружения (`config.php`)
```php
// === ИИ-модерация (OpenRouter / Gemini Flash Lite) ===
const OPENROUTER_API_KEY        = 'YOUR_OPENROUTER_KEY';
const OPENROUTER_MODEL          = 'google/gemini-2.5-flash-lite';
const OPENROUTER_PROXY          = ''; // Опционально: 'socks5h://127.0.0.1:10800'
const OPENROUTER_MAX_RETRIES    = 2;     // Количество попыток при 429/502/503/таймаутах (1 = без повторов, 2 = до 2 попыток)
const OPENROUTER_RETRY_DELAY_MS = 1500;  // Пауза перед повтором запроса (в миллисекундах)
const AI_MODERATION_ENABLED     = false; // true: блокировка нарушений и автозапрос оплаты
const AI_ADVISORY_MODE          = true;  // true: подсказки вердикта ИИ в карточке админа
const AI_AUTO_QUEUE_FREE        = false; // true: обычные объявления ("free") сразу попадают в очередь
const AI_AUTO_QUEUE_COMMERCIAL  = false; // true: коммерческие ("commercial") тоже сразу попадают в очередь (при AI_MODERATION_ENABLED = false)
const AI_AUTO_QUEUE_MIN_CONFIDENCE = 0.80; // Минимальная уверенность ИИ (0.0 - 1.0) для авто-очереди

// === Эквайринг ЮKassa (Банковские карты / СБП / ЮMoney) ===
const YOOKASSA_ENABLED        = true;  // true: включен прием платежей (включая ручные счета админа)
const YOOKASSA_TEST_MODE      = true;  // true: тестовый магазин (оплата тестовой картой), false: боевой магазин
const YOOKASSA_FORCE_SBP      = false; // true: ограничивать оплату только СБП (только при YOOKASSA_TEST_MODE = false); false: все доступные методы
const YOOKASSA_AUTO_QUEUE     = false; // true: авто-очередь после оплаты, false: карточка админу на ручной постинг
const YOOKASSA_SHOP_ID        = 'YOUR_SHOP_ID';
const YOOKASSA_SECRET_KEY     = 'YOUR_YOOKASSA_SECRET_KEY';
const YOOKASSA_TEST_SHOP_ID   = 'YOUR_TEST_SHOP_ID';
const YOOKASSA_TEST_SECRET_KEY= 'YOUR_YOOKASSA_TEST_SECRET_KEY';
const YOOKASSA_WEBHOOK_URL    = 'https://your-domain.example/yookassa_webhook.php';
const AD_COMMERCIAL_PRICE     = 50.00; // Стоимость публикации коммерческого объявления: 50 рублей
const YOOKASSA_RECEIPT_EMAIL  = 'receipt@example.com';
const YOOKASSA_RETURN_URL     = 'https://max.ru';

// === Автомодерация комментариев канала (Task 13) ===
const COMMENTS_MODERATION_ENABLED      = true;  // Включение/выключение автомодерации
const MAX_COMMENTS_CHAT_ID             = '0';   // '0' или пустая строка — все ветки постов канала
const COMMENTS_MODERATION_NOTIFY_ADMIN = true;  // Отправка карточки об удалении администратору в ЛС
const COMMENTS_MODERATION_DELETE_ADMIN = false; // true — удалять запрещенные комментарии админа (тест); false — не трогать админа

// === ЮKassa MCP Сервер и платные закрепы в канале (Task 21, 22) ===
const YOOKASSA_MCP_URL          = 'https://mcp.yookassa.ru';
const YOOKASSA_MCP_TOKEN        = 'YOUR_YOOKASSA_MCP_TOKEN';      // Токен авторизации MCP ЮKassa
const YOOKASSA_MCP_CACHE_TTL    = 86400;                          // Время жизни кэша схемы tools (24 часа)
const PIN_SLOT_ENABLED          = true;                           // Включение функционала платных закрепов
const PIN_PAYMENT_TRANSPORT     = 'mcp';                          // 'mcp' (по умолчанию) или 'rest_sbp'
const MCP_DEMO_TRACE_TO_ADMIN   = true;                           // Живая телеметрия MCP/LLM администратору
const OPENROUTER_PIN_MODEL      = 'google/gemini-3.5-flash-lite'; // Выделенная модель для закрепов (Vision + MCP)
const PIN_TARIFF_6H_PRICE       = 100.00;                         // Закреп на 6 часов
const PIN_TARIFF_12H_PRICE      = 180.00;                         // Закреп на 12 часов
const PIN_TARIFF_24H_PRICE      = 300.00;                         // Закреп на 24 часа
```

### 11.2. Сценарии работы системы флагов

| Сценарий | `AI_MODERATION_ENABLED` | `AI_ADVISORY_MODE` | `YOOKASSA_ENABLED` | `YOOKASSA_AUTO_QUEUE` | Описание поведения |
|---|:---:|:---:|:---:|:---:|---|
| **1. Рост базы (Бесплатно)** | `false` | `true` | `false` | — | Все объявления бесплатны. Админ видит в карточке подсказку ИИ (`КОММЕРЦИЯ`/`ЧАСТНОЕ`/`ЗАПРЕЩЕНО`) и сам решает, как модерировать. |
| **1б. Рост базы + Авто-очередь ИИ** | `false` | `true` | `true`/`false` | `false` | При `AI_AUTO_QUEUE_FREE = true` (и опционально `AI_AUTO_QUEUE_COMMERCIAL = true`) безопасные объявления с уверенностью `>= AI_AUTO_QUEUE_MIN_CONFIDENCE` сразу ставятся в очередь, а админ получает карточку в статусе `queue` для контроля. `banned` и `error` остаются на ручной проверке. |
| **2. Ручная модерация коммерции (СБП 50 ₽, Текущий боевой)** | `false` | `true` | `true` | `false` | Пользователи не блокируются автоматически. Админ лично решает, кому отправить счет по кнопке `[ 💳 Платное (СБП 50 ₽) ]`. После оплаты через СБП карточка админа обновляется на `✅ Оплачено`, и админ лично нажимает `Опубликовать`. В канале пост публикуется в чистом виде (без пометок оплаты). |
| **3. Полуавтомат (Авто-запрос оплаты + Админ)** | `true` | `true` | `true` | `false` | Коммерческие посты автоматически требуют 50 ₽. После оплаты пользователем карточка с пометкой `💰 Оплата: ✅ Оплачено` приходит админу в ЛС, и админ лично нажимает `Опубликовать`. |
| **4. Полный автомат** | `true` | `true` | `true` | `true` | Нарушения (`banned`) блокируются мгновенно. Коммерция после оплаты автоматически поступает в очередь публикации без участия человека. |

### 11.3. Диагностика и тестирование CLI
```bash
# 1. Проверка связи с OpenRouter через прокси и классификации 6 кейсов:
php scripts/test_ai_moderation.php

# 2. Проверка создания платежа в ЮKassa (тест или боевой магазин):
php scripts/test_yookassa.php

# 3. Тесты коммерческой оплаты СБП 50 ₽ (Task 15):
php tests/test_commercial_post_formatting.php    # форматирование поста и карточек (включая отмену)
php tests/test_commercial_keyboards.php          # кнопки модератора и оплаты СБП
php tests/test_commercial_payment_lifecycle.php  # жизненный цикл платежа, webhook и ручной проверки

# 4. Комплексные тесты обработчика вебхука и логики UI:
php tests/test_yookassa_webhook.php
php tests/test_stage_5_payment_ui_and_flags.php
php tests/test_ai_resilience.php
php tests/test_ai_auto_queue_free.php
php tests/test_ai_auto_queue_commercial.php

# 5. Тесты форматирования телефонов и неразрывных пробелов (Task 16, 17):
php tests/test_phone_formatting.php
php tests/test_non_breaking_phone.php

# 6. Тесты связи с администратором в меню «Правила» (Task 19):
php tests/test_rules_admin_link.php

# 7. Тесты индикатора активности автора в карточке модератора (Task 20):
php tests/test_user_ad_stats.php

# 8. Тесты и диагностика ЮKassa MCP, закрепов и трейсинга (Task 21–24):
php scripts/test_mcp_debug.php                  # сквозная проверка подключения к MCP и OpenRouter (Vision + Tool Calling)
php scripts/watch_mcp.php                       # live-монитор трейсов logs/mcp_demo_trace.jsonl в консоли
php scripts/cron_check_mcp_payments.php --watch # фоновый авто-опрос MCP-платежей (каждые 5 сек)
php tests/test_yookassa_mcp.php                 # валидация MCP JSON-RPC клиента и кэширования tools
php tests/test_pinned_post_service.php          # проверка доступности слотов, тарифов и автоснятия
php tests/test_mcp_demo_tracer.php              # проверка McpDemoTracer и маскирования секретов
php tests/test_pin_loading_flow.php             # проверка UX Loading State при выборе тарифа
php tests/test_pin_payment_check.php            # проверка ручного и fallback-опроса статуса оплаты
php tests/test_mcp_demo_polish.php              # проверка полировки демо-режима и команды /unpin
```

### 11.4. Логирование и аудит
* `logs/ai_errors.log` — сетевые ошибки запросов к OpenRouter через SOCKS5.
* `logs/yookassa.log` — запросы создания платежей, входящие Webhook-события и верификация статусов.
* `logs/webhook.log` — основной поток входящих апдейтов от MAX.
  *(После проверки вернуть активность: `UPDATE bufer_baraholka_bot SET is_active = 1;`)*.

---

## 12. Парсер донорских каналов MAX (`PyMax` + PHP-импортер)

Парсер предназначен для первичного наполнения канала-барахолки объявлениями из публичных донорских каналов MAX с использованием отдельного пользовательского аккаунта (SIM-карты).

### 12.1. Установка Python-зависимостей в `venv`
```bash
cd /var/www/html/yookassa-mcp-classifieds-agent
python3 -m venv venv
source venv/bin/activate
pip install -r scripts/parser/requirements.txt
```

### 12.2. Настройка конфигураций
1. **Конфиг Python-коллектора (`scripts/parser/config.json`):**
   ```bash
   cp scripts/parser/config.sample.json scripts/parser/config.json
   ```
   Укажите номер телефона SIM-карты (`phone`), список донорских каналов (`channels`), паттерны очистки (`strip_patterns`) и лимиты (`max_posts_per_run`, `delay_min_sec`, `delay_max_sec`).
2. **Конфиг PHP-импортера (`config.php`):**
   ```php
   const PARSER_ENABLED        = true;  // Включение PHP-импортера
   const PARSER_AUTO_QUEUE     = true;  // true — сразу в очередь list_message; false — на модерацию админу
   const PARSER_AI_FILTER      = true;  // Фильтрация спама и рекламы через AiModerator
   const PARSER_MAX_TEXT_LEN   = 970;   // Максимальная длина текста объявления
   ```

### 12.3. Первичная авторизация SIM-карты (`auth_pymax.py`)
Выполняется один раз интерактивно на сервере (по SMS-коду или QR-коду):
```bash
source venv/bin/activate
python scripts/parser/auth_pymax.py
```
Сессия сохраняется в `cache/pymax_session/userbot.sqlite` (директория исключена из Git).

### 12.4. Запуск по Cron и тестирование
Рекомендуемый интервал запуска — каждые **15–30 минут** (для снижения риска блокировки аккаунта):
```cron
# Сбор новых постов из донорских каналов и импорт в очередь барахолки (каждые 20 минут)
*/20 * * * * cd /var/www/html/yookassa-mcp-classifieds-agent && /var/www/html/yookassa-mcp-classifieds-agent/venv/bin/python scripts/parser/fetch_channels.py >> logs/parser.log 2>&1 && /usr/bin/php scripts/import_parsed_ads.php >> logs/parser.log 2>&1
```
Проверка автономного PHP-теста:
```bash
php tests/test_parsed_ads_import.php
```
