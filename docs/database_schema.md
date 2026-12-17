# 🗄️ Структура и схема базы данных

Бот мессенджера MAX работает с **полностью отдельной изолированной базой данных MySQL/MariaDB** (`max_bd_baraholka`), что исключает коллизии идентификаторов пользователей и обеспечивает независимость от других ботов.

Полный исходный DDL-скрипт инициализации находится в корневом файле [`schema.sql`](../schema.sql).

---

## 1. Структура таблиц базы данных

### 1.1. Таблица объявлений (`base_baraholka`)
Хранит все созданные, промодерированные и опубликованные объявления пользователей мессенджера MAX.

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Уникальный ID объявления |
| `chat_id` | `VARCHAR(64)` | `INDEX` | ID автора объявления (числовой `user_id` пользователя в MAX или `'parser'` для импортированных постов) |
| `source_type` | `VARCHAR(32)` | - | Источник объявления: `'bot'` (по умолчанию) или `'parser'` (из донорского канала) |
| `source_channel` | `VARCHAR(128)` | `UNIQUE (с source_message_id)` | ID или username донорского канала MAX |
| `source_message_id` | `VARCHAR(128)` | `UNIQUE (с source_channel)` | ID сообщения в донорском канале MAX (защита от дублей) |
| `username` | `VARCHAR(255)` | - | Никнейм автора в MAX (при наличии) |
| `firstname` | `VARCHAR(255)` | - | Имя автора |
| `lastname` | `VARCHAR(255)` | - | Фамилия автора |
| `phone` | `VARCHAR(32)` | - | Нормализованный контактный телефон (`+7...`) |
| `text` | `TEXT` | - | Текст объявления (до 970 символов) |
| `moder` | `TINYINT` | `INDEX` | Статус модерации: `0` — черновик (пользователь еще вводит текст/фото), `1` — проверено пользователем и отправлено на модерацию / готово к публикации, `2` — отклонено администратором |
| `post` | `TINYINT` | `INDEX` | Статус публикации: `0` — не опубликовано в канале, `1` — опубликовано в канале MAX |
| `channel_message_id` | `VARCHAR(64)` | - | Идентификатор опубликованного сообщения в целевом канале MAX |
| `date` | `DATETIME` | `INDEX` | Дата и время создания записи |
| `published_at` | `DATETIME` | - | Дата и точное время публикации объявления в канале MAX |
| `pay_type` | `VARCHAR(32)` | - | Тариф/статус процесса оплаты: `free` (бесплатное частное), `commercial_pending` (выставлен счет админом на оплату), `commercial_paid` (успешно оплачено через СБП/ЮKassa), `commercial_cancelled` (отменено автором), `pin_checking` (идет проверка ИИ и генерация счета закрепа через MCP), `pin_pending` (выставлен счет на закреп, бронь 15 мин), `pin_paid` (закреп успешно оплачен) |
| `pay_comment` | `VARCHAR(255)` | - | Служебный комментарий к тарифу / платежу |
| `pay_status` | `TINYINT` | - | Статус оплаты: `0` — не оплачено / ожидается оплата, `1` — оплачено |
| `ai_verdict` | `VARCHAR(32)` | `INDEX` | Вердикт ИИ-модератора: `free`, `commercial`, `banned`, `error` |
| `ai_comment` | `VARCHAR(512)` | - | Пояснение ИИ к вердикту (причина классификации) |
| `ai_confidence` | `FLOAT` | - | Степень уверенности модели ИИ (`0.0 - 1.0`) |
| `yookassa_payment_id` | `VARCHAR(64)` | `INDEX` | Идентификатор платежной сессии в ЮKassa |
| `yookassa_payment_url` | `VARCHAR(512)` | - | URL-ссылка на страницу оплаты заказа в ЮKassa |
| `pin_duration_hours` | `INT` | - | Длительность закрепа в топе канала в часах (`6`, `12`, `24`) |
| `pin_price` | `DECIMAL(10,2)` | - | Стоимость услуги закрепа (руб.) |
| `pin_status` | `ENUM(...)` | `INDEX` | Статус закрепления: `none`, `pending_payment`, `paid`, `active`, `expired`, `cancelled` |
| `pin_reserved_at` | `DATETIME` | `INDEX` | Время фиксации брони слота закрепа (15-минутный таймаут ожидания оплаты) |
| `pin_until` | `DATETIME` | `INDEX` | Время планового окончания закрепа в топе канала |
| `pinned_at` | `DATETIME` | - | Время фактической публикации и закрепления в канале |
| `pinned_message_id` | `VARCHAR(64)` | - | Идентификатор закрепленного сообщения (`mid`) в MAX API |
| `mcp_payment_id` | `VARCHAR(64)` | `INDEX` | Идентификатор платежа, созданного агентом через ЮKassa MCP |
| `mcp_payment_url` | `VARCHAR(512)` | - | Ссылка на подтверждение оплаты (confirmation_url) из ЮKassa MCP |

---

### 1.2. Буфер пользователей и FSM-состояний (`bufer_baraholka_bot`)
Выполняет двойную роль:
1. **Реестр пользователей бота для массовых рассылок (`broadcast`):** фиксирует каждого пользователя, когда-либо запустившего бота или отправившего сообщение (`chat_id`, `name`, `username`, `phone`, флаг активности `is_active`).
2. **FSM-буфер состояний:** отслеживает текущий шаг пользователя или администратора в пошаговых мастерах (`/adds`, `/stepone`, `/addphoto`, `/broadcast`, `/broadcast_media_*` и т.д.).

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Внутренний идентификатор записи |
| `chat_id` | `VARCHAR(64)` | `UNIQUE` | Уникальный ID пользователя в MAX (`user_id`) |
| `name` | `VARCHAR(255)` | - | Имя пользователя в MAX (из профиля) |
| `username` | `VARCHAR(255)` | - | Никнейм пользователя в MAX (`@username`) |
| `phone` | `VARCHAR(32)` | - | Контактный номер телефона (если известен из объявлений) |
| `comand` | `VARCHAR(64)` | - | Текущее FSM-состояние (`/adds`, `/broadcast` и т.д., пусто `''` в меню) |
| `status` | `INT` | - | Числовой флаг состояния (по умолчанию `1`) |
| `is_active` | `TINYINT` | `INDEX` | Флаг активности пользователя для рассылок (`1` — активен, `0` — заблокировал бота) |
| `last_referral_prompt_date` | `DATE` | - | Дата последней отправки реферальной просьбы поделиться каналом (`Europe/Moscow`) |
| `created_at` | `DATETIME` | - | Дата первого обращения к боту (регистрация) |
| `updated_at` | `DATETIME` | - | Метка времени последней активности в боте |

---

### 1.3. Фотографии к объявлениям (`base_photo_baraholka`)
Хранит облачные токены медиафайлов платформы MAX, прикрепленных к объявлениям.

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Внутренний ID записи |
| `id_base` | `INT` | `INDEX, FK` | Внешний ключ к `base_baraholka.id` (каскадное удаление `ON DELETE CASCADE`) |
| `photo_id` | `VARCHAR(512)` | - | Облачный файловый токен (`payload.token`) в MAX API |
| `photo_url` | `VARCHAR(1024)` | - | Прямой URL файла в MAX для передачи в мультимодальный анализ OpenRouter Vision |
| `caption` | `VARCHAR(255)` | - | Необязательная текстовая подпись к фото |

---

### 1.4. Таблица привязки служебных сообщений (`max_bot_messages`)
Фиксирует отправленные ботом служебные сообщения (сообщения модерации админу, черновики предпросмотра) для их последующей обработки или редактирования.

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Внутренний ID записи |
| `post_id` | `INT` | `INDEX` | ID объявления из `base_baraholka` |
| `message_id` | `VARCHAR(64)` | - | ID сообщения в API MAX |
| `command` | `VARCHAR(64)` | `INDEX` | Контекст сообщения (`admin_moderation`, `user_preview` и др.) |
| `created_at` | `DATETIME` | - | Дата и время отправки |

---

### 1.5. Журнал массовых рассылок (`broadcast_log`)
Хранит историю, медиавложения, статусы и детальную статистику рассылок администратора пользователям бота.

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Уникальный ID рассылки |
| `start_time` | `DATETIME` | - | Время фактического запуска отправки (NULL для черновиков) |
| `end_time` | `DATETIME` | - | Время завершения рассылки или остановки |
| `message` | `TEXT` | - | Текст рассылки (поддерживает HTML-разметку) |
| `media_type` | `ENUM('none', 'image', 'video')` | - | Тип прикрепленного медиафайла (`none`, `image`, `video`) |
| `media_token` | `VARCHAR(512)` | - | Облачный токен медиафайла в MAX API |
| `img` | `VARCHAR(512)` | - | Устаревшее поле токена фото (для обратной совместимости) |
| `status` | `ENUM('draft', 'ready', 'running', 'completed', 'cancelled')` | `INDEX` | Жизненный цикл рассылки |
| `total_count` | `INT` | - | Общее число целевых пользователей на момент старта |
| `success_count` | `INT` | - | Число успешно доставленных сообщений |
| `fail_count` | `INT` | - | Число ошибок отправки |
| `error` | `TEXT` | - | Журнал ошибок отправки |
| `created_at` | `DATETIME` | - | Дата и время создания рассылки администратором |

---

### 1.6. Очередь отложенных публикаций по Cron (`list_message`)
Хранит очередь объявлений, ожидающих публикации в канал MAX скриптом Cron ([list_post.php](../list_post.php)) с интервалом 15 минут (принцип FIFO — первым пришел, первым опубликован).

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Порядковый ID позиции в очереди |
| `post_id` | `INT` | `INDEX, FK` | Внешний ключ к `base_baraholka.id` (каскадное удаление `ON DELETE CASCADE`) |
| `date` | `DATETIME` | - | Дата и точное время добавления объявления в очередь |

---

### 1.7. Таблица сессий инкогнито-диалогов (`admin_conversations`)
Хранит изолированные активные сессии переписки между администратором и пользователем через бота (анонимно для пользователя):

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Уникальный ID диалога |
| `admin_id` | `VARCHAR(64)` | `INDEX` | MAX User ID администратора |
| `user_id` | `VARCHAR(64)` | `INDEX` | MAX User ID пользователя |
| `ad_id` | `INT` | - | ID объявления (если диалог начат по конкретному объявлению) |
| `status` | `ENUM` | `INDEX` | Статус сессии: `waiting_admin_input`, `waiting_user_reply`, `active`, `closed` |
| `created_at` | `DATETIME` | - | Дата и время открытия диалога |
| `updated_at` | `DATETIME` | - | Метка времени последней активности в диалоге |

---

### 1.9. Журнал сообщений инкогнито-диалогов (`admin_conversation_messages`)
Хранит историю сообщений для аудита службы поддержки и модерации:

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Уникальный ID сообщения |
| `conversation_id` | `INT` | `INDEX, FK` | Внешний ключ к `admin_conversations.id` (каскадное удаление `ON DELETE CASCADE`) |
| `sender_role` | `ENUM('admin', 'user')` | - | Роль отправителя: администратор или пользователь |
| `sender_id` | `VARCHAR(64)` | - | MAX User ID автора сообщения |
| `message_text` | `TEXT` | - | Текст отправленного сообщения |
| `created_at` | `DATETIME` | - | Дата и время отправки сообщения |

---

### 1.10. Журнал автомодерации комментариев (`comments_moderation_log`)
Хранит полную историю удаленных сообщений из комментариев канала и групповых чатов для аудита безопасности и защиты от спама:

| Поле | Тип | Индекс | Описание |
|---|---|---|---|
| `id` | `INT AUTO_INCREMENT` | `PRIMARY KEY` | Уникальный ID инцидента |
| `chat_id` | `VARCHAR(64)` | `INDEX` | ID чата/канала комментариев в MAX |
| `message_id` | `VARCHAR(64)` | - | ID удаленного сообщения (`mid`) |
| `user_id` | `VARCHAR(64)` | `INDEX` | MAX User ID автора сообщения |
| `user_name` | `VARCHAR(255)` | - | Имя автора сообщения |
| `username` | `VARCHAR(255)` | - | Никнейм автора (`@username`) |
| `message_text` | `TEXT` | - | Исходный текст удаленного сообщения |
| `matched_word` | `VARCHAR(255)` | - | Обнаруженное стоп-слово / триггер регулярного выражения |
| `category` | `VARCHAR(64)` | - | Категория нарушения (`user_blacklist`, `profanity`, `drugs`, `extremism`, `illegal_goods`, `scam`) |
| `deleted_at` | `DATETIME` | `INDEX` | Дата и время удаления сообщения |

---

## 2. Методы класса `Db` (`classes/Db.php`)

Класс `Db` спроектирован по паттерну Singleton и инкапсулирует безопасные параметризованные запросы к базе данных через PDO:

| Метод | Назначение |
|---|---|
| `getInstance(): Db` | Получение единого экземпляра подключения. |
| `getPdo(): ?PDO` | Получение нативного дескриптора PDO для выполнения миграций и транзакций. |
| `isConnected(): bool` | Проверка доступности соединения с БД (с автоматическим реконнектом). |
| `getLastError(): string` | Возвращает текст последней ошибки PDO при сбое. |
| `lastInsertId(): ?string` | Возвращает ID последней вставленной строки в БД. |
| `setCommand($chat_id, $comand): void` | Устанавливает или обновляет FSM-состояние пользователя в `bufer_baraholka_bot`. |
| `getUserCommand($chat_id): string` | Получает текущее FSM-состояние пользователя. |
| `clearUserCommand($chat_id): void` | Удаляет состояние пользователя из буфера (выход в главное меню). |
| `countTodayAds($chat_id): int` | Считает количество поданных объявлений за текущие сутки (для проверки суточного лимита `AD_DAILY_LIMIT`). |
| `getUserAdStats($chat_id): array` | Возвращает статистику поданных объявлений пользователя: за последние 3 дня (`count_3days`) и за все время (`count_total`). Исключает незавершенные черновики. |
| `createAd($chat_id, $user, $fn, $ln, $ph, $text): ?string` | Создает запись черновика в `base_baraholka` (`moder = 0, post = 0`) и возвращает ее ID. |
| `getDraftId($chat_id): ?int` | Находит активный незавершенный черновик (`moder = 0, post = 0`). |
| `getAdInfo($id): ?array` | Получает полные данные объявления по ID. |
| `deleteAd($id): void` | Удаляет объявление и все прикрепленные к нему токены фото (каскадно). |
| `addAdPhoto($ad_id, $photo_id, ?string $photo_url = null): bool` | Привязывает облачный токен и прямой URL фото платформы MAX к объявлению. |
| `getAdPhotos($ad_id): array` | Возвращает массив фотографий объявления (`photo_id`, `photo_url`). |
| `countAdPhotos($ad_id): int` | Считает количество фото, прикрепленных к объявлению (максимум 10). |
| `setAdModeration($id, $moder, $post, $pubAt): bool` | Обновляет статусы проверки модератором (`moder`) и публикации (`post`, `published_at`). |
| `saveChannelMessageId($id, $msg_id): bool` | Фиксирует ID сообщения опубликованного поста в канале. |
| `saveAdminCardMessageId($postId, $msgId): bool` | Сохраняет или обновляет (`upsert`) связку ID карточки администратора (`admin_card`) без дублирования. |
| `getAdminCardMessageId($postId): ?string` | Возвращает актуальный `message_id` карточки администратора для редактирования на месте. |
| `saveAdminMessage($postId, $msgId, $cmd): bool` | Сохраняет произвольное служебное сообщение в `max_bot_messages`. |
| `getAdminMessageId($postId, $cmd): ?string` | Возвращает `message_id` по команде/типу. |
| `addToQueue(int $postId): bool` | Добавляет объявление в очередь `list_message` (с защитой от повторного добавления). |
| `removeFromQueue(int $postId): bool` | Удаляет объявление из очереди `list_message`. |
| `isInQueue(int $postId): bool` | Проверяет, находится ли объявление в очереди публикации. |
| `getNextQueuePost(): ?int` | Извлекает первое объявление из очереди публикации (FIFO). |
| `getQueueCount(): int` | Возвращает общее количество объявлений в очереди. |
| `getQueuePosition(int $postId): ?int` | Возвращает порядковый номер (позицию) объявления в очереди. |
| `getAllUnpublishedApprovedWithoutQueue(): array` | Выбирает для массового добавления все проверенные (`moder = 1`), неопубликованные (`post = 0`) посты, отсутствующие в очереди. |
| `updateAdText(int $postId, string $text): bool` | Обновляет отредактированный администратором текст объявления в БД. |
| `getUserAds($chat_id, $limit = 5): array` | Возвращает список последних объявлений пользователя. |
| `getUserAdStats($chat_id): array` | Возвращает статистику активности автора за 1 быстрый запрос: `['three_days' => int, 'total' => int]`. |
| `startConversation($adminId, $userId, $adId): int` | Открывает новую сессию диалога между администратором и пользователем. |
| `getActiveConversationByAdmin($adminId): ?array` | Возвращает текущий активный диалог администратора. |
| `getActiveConversationByUser($userId): ?array` | Возвращает текущий активный диалог для пользователя. |
| `getConversationById($convId): ?array` | Получает параметры сессии по ее ID. |
| `updateConversationStatus($convId, $status): bool` | Обновляет статус сессии диалога. |
| `closeConversation($convId): bool` | Закрывает сессию диалога (статус `closed`). |
| `closeAllConversationsForUser($userId): bool` | Принудительно закрывает все открытые диалоги пользователя. |
| `closeAllConversationsForAdmin($adminId): bool` | Принудительно закрывает все открытые диалоги администратора. |
| `logConversationMessage($convId, $role, $senderId, $text): bool` | Записывает сообщение в журнал аудита `admin_conversation_messages`. |
| `getConversationMessages($convId, $limit = 50): array` | Возвращает историю сообщений диалога. |
| `logDeletedComment($chatId, $mid, $userId, $name, $user, $text, $word, $cat): bool` | Фиксирует удаленный модератором комментарий в таблице `comments_moderation_log`. |
| `isPinSlotAvailable(): bool` | Проверяет доступность слота закрепа в канале с учетом активных, оплаченных и 15-минутной брони `pending_payment`. |
| `getActivePin(): ?array` | Возвращает текущий активный закреп в канале (`id`, `pin_until`, `pinned_message_id`, `chat_id`). |
| `reservePinSlot(int $adId, int $hours, float $price, string $mcpPaymentId, string $mcpPaymentUrl): bool` | Резервирует слот закрепа на 15 минут с выставлением `pin_reserved_at = NOW()`. |
| `cancelPinReservation(int $adId): bool` | Снимает бронь слота при отказе пользователя (`pin_status = 'cancelled'`). |
| `setPinPaid(int $adId): bool` | Фиксирует успешную оплату закрепа (`pin_status = 'paid'`, `pay_status = 1`). |
| `activatePin(int $adId, string $messageId, int $hours): bool` | Активирует закреп в канале при публикации админом: выставляет `pin_status = 'active'`, `pinned_at = NOW()`, `pin_until = NOW() + N ч`. |
| `getExpiredPins(): array` | Выбирает истекшие по времени закрепы (`pin_status = 'active' AND pin_until <= NOW()`) для Cron-скрипта. |
| `markPinExpired(int $adId): bool` | Переводит статус закрепа в `expired`. |
| `getAdByMcpPaymentId(string $paymentId): ?array` | Находит объявление по идентификатору платежа ЮKassa MCP. |

---

## 3. Развертывание и миграция

### Первичная установка чистой базы:
```bash
mysql -u root -p < schema.sql
```

### Накат миграций на существующую рабочую базу на сервере:
1. Очередь публикаций (Задача 06):
```bash
mysql -u root -p max_bd_baraholka < migrations/06_create_list_message.sql
```
2. Инкогнито-диалоги админа с пользователем (Задача 07):
```bash
php scripts/migrate_07.php
# или напрямую через mysql:
mysql -u root -p max_bd_baraholka < migrations/07_create_admin_conversations.sql
```
3. ИИ-модерация и платежи ЮKassa (Задача 10):
```bash
php scripts/migrate_10.php
# или напрямую через mysql:
mysql -u root -p max_bd_baraholka < migrations/10_payment_and_ai_fields.sql
```
4. Журнал автомодерации комментариев (Задача 13):
```bash
php scripts/migrate_13.php
# или напрямую через mysql:
mysql -u root -p max_bd_baraholka < migrations/13_comments_moderation.sql
```
5. Платные закрепы через ЮKassa MCP и OpenRouter Vision (Задача 21):
```bash
php scripts/migrate_21.php
# или напрямую через mysql:
mysql -u root -p max_bd_baraholka < migrations/21_pinned_posts_and_mcp.sql
```

---

## 4. Контроль целостности и жизненный цикл черновиков (Anti-Duplicate & Guard)

* **Идемпотентность переходов состояний:**
  * Запись является черновиком **исключительно** при `moder = 0 AND post = 0`.
  * При первом нажатии «Опубликовать» статус переходит в `moder = 1, post = 0`, а кнопки черновика в сообщении удаляются через `PUT /messages` (`editMessage`).
  * Повторные попытки вызова `publish_{id}` или `text_only_{id}` для записей с `moder != 0` блокируются на уровне бизнес-логики: повторные карточки администратору не высылаются, токены ИИ повторно не расходуются.
* **Защита от несанкционированного удаления:**
  * Метод удаления `delete_{id}` доступен строго при совпадении автора (`chat_id === user_id`) и только для активных черновиков (`moder = 0 AND post = 0`).
  * Удаление объявлений, уже переданных на модерацию (`moder = 1`) или опубликованных (`post = 1`), из пользовательского интерфейса заблокировано.
