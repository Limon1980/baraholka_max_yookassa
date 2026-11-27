# MAX Classifieds Bot (YooKassa & AI Moderation)

Автономный бот модерации и монетизации доски объявлений в мессенджере **MAX** с ИИ-модерацией (**OpenRouter / Gemini Flash Lite**) и классическим эквайрингом **ЮKassa** (`YooKassaClient` — банковские карты, включая тестовые карты sandbox-магазина, СБП, ЮMoney).

---

## Основные возможности

| Задача | Решение в проекте | Результат |
|---|---|---|
| Подача объявлений в MAX | Пошаговый мастер (FSM) с загрузкой фото и валидацией контактов | Удобная подача объявлений прямо в мессенджере |
| Модерация объявлений и комментариев | ИИ-агент (`AiModerator`, `CommentModerator`) и интерактивная карточка администратора | Разделение `free` / `commercial` / `banned`, очистка спама в комментариях |
| Монетизация коммерческих постов | Выставление счетов через REST API **ЮKassa** (`YooKassaClient`) + Webhook | Автоматическая проверка оплаты и передача на публикацию |
| Отложенные публикации и рассылки | Очередь публикаций (`list_post.php`) и фоновая рассылка по базе пользователей | Регулируемая частота постов в канале |

---

## Архитектура и поток взаимодействия

```text
+-------------------+         +-------------------------+         +---------------------------+
|                   | Webhook |                         |  REST   |                           |
|   MAX Bot User    | <-----> |    PHP Orchestrator     | <-----> | OpenRouter LLM            |
| (MAX Messenger)   |   API   | (bot_handler.php / FSM) |   API   | (Text Moderation)         |
+-------------------+         +------------+------------+         +---------------------------+
                                           |
                                           | REST API v3
                                           v
                              +------------+------------+
                              |      ЮKassa API         |
                              | (YooKassaClient)        |
                              +------------+------------+
                                           |
                                           v
                              +------------+------------+
                              |         MySQL           |
                              |   (max_bd_baraholka)    |
                              +-------------------------+
```

### Режимы оплаты ЮKassa
* По умолчанию в `config.sample.php` включён тестовый режим **`YOOKASSA_TEST_MODE = true`** и **`YOOKASSA_FORCE_SBP = false`**: на странице оплаты ЮKassa доступны все подключённые методы, включая **оплату тестовой банковской картой** в тестовом магазине ЮKassa.
* При переходе на боевой магазин установите `YOOKASSA_TEST_MODE = false` (и при необходимости `YOOKASSA_FORCE_SBP = true` для ограничения оплаты только СБП).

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

### 3. Конфигурация
Скопируйте шаблон конфигурации и словаря модерации (опционально):
```bash
cp config.sample.php config.php
cp config/moderation_words.sample.php config/moderation_words.php
```
Заполните в `config.php` основные параметры:
1. `MAX_BOT_TOKEN` — токен бота в мессенджере MAX (и `MAX_CHANNEL_CHAT_ID`, `MAX_ADMIN_USER_ID`).
2. `DB_HOST` / `DB_NAME` / `DB_USER` / `DB_PASS` — реквизиты MySQL (`max_bd_baraholka`).
3. `OPENROUTER_API_KEY` — ключ OpenRouter (`OPENROUTER_MODEL = 'google/gemini-2.5-flash-lite'`).
4. `YOOKASSA_TEST_SHOP_ID` / `YOOKASSA_TEST_SECRET_KEY` (или боевые `YOOKASSA_SHOP_ID` / `YOOKASSA_SECRET_KEY`).
5. `MAX_WEBHOOK_URL` / `YOOKASSA_WEBHOOK_URL` — публичные HTTPS-адреса вашего сервера.

### 4. Webhook и Cron
Зарегистрируйте Webhook в MAX и настройте фоновую очередь публикаций:
```bash
php set_webhook.php set
```
```cron
# Очередь отложенной публикации объявлений (каждые 15 минут)
*/15 * * * * /usr/bin/php /var/www/html/yookassa-mcp-classifieds-agent/list_post.php >> /var/www/html/yookassa-mcp-classifieds-agent/logs/cron.log 2>&1
```

---

## Тестирование

Автономные CLI-тесты в `tests/*.php` работают без `config.php` и без локальной БД:
```bash
php tests/test_yookassa_webhook.php
php tests/test_commercial_payment_lifecycle.php
php tests/test_comments_moderation.php
```

---

## Документация проекта

* [Архитектура системы](docs/architecture.md)
* [Развёртывание и эксплуатация](docs/deployment.md)
* [Схема базы данных](docs/database_schema.md)
* [Интеграция с MAX API](docs/max_api_guide.md)
* [Полный индекс документации и история этапов](docs/README.md)
