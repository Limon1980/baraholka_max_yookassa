# 📡 Руководство по взаимодействию с MAX API

Официальная документация платформы MAX: [https://dev.max.ru/docs-api](https://dev.max.ru/docs-api)

---

## 1. Базовые параметры API

* **Базовый URL (Production):** `https://platform-api2.max.ru`
* **Лимит частоты запросов:** До **30 RPS** (запросов в секунду).
* **Авторизация:** HTTP-заголовок `Authorization: <MAX_BOT_TOKEN>` передается в каждом запросе.
* **Формат данных:** `application/json` (кодировка UTF-8).
* **Форматирование текста:** Поддерживается HTML (`"format": "html"`) или Markdown (`"format": "markdown"`). Разрешены теги: `<b>`, `<i>`, `<code>`, `<pre>`, `<a>`. Передавать пустую строку `"format": ""` запрещено — для plain-text поле `format` должно отсутствовать в JSON-теле запроса.
  > **Важно по тегу `<a>`:** В атрибуте `href` поддерживаются только веб-ссылки по протоколам `http://` и `https://` (без пробелов в URL). Схема `tel:` платформой не поддерживается и выводится как открытый текст. Номера телефонов в тексте передаются в стандартном формате (`+7 9XX XXX-XX-XX`) без тегов — мобильные клиенты MAX (iOS / Android) нативно распознают их и делают кликабельными для звонка.

---

## 2. Безопасность и сертификаты Минцифры РФ

Сервер API мессенджера MAX (`platform-api2.max.ru`) использует TLS-сертификат, подписанный Национальным Удостоверяющим Центром РФ (Минцифры).

### 2.1. Исходящие запросы cURL (сервер бота ➡️ MAX API)
В операционных системах Linux (Ubuntu) необходимо установить доверенные корневые сертификаты:
```bash
curl -k https://gu-st.ru/content/lending/russian_trusted_root_ca_pem.crt -o /usr/local/share/ca-certificates/russian_trusted_root_ca.crt
curl -k https://gu-st.ru/content/lending/russian_trusted_sub_ca_pem.crt -o /usr/local/share/ca-certificates/russian_trusted_sub_ca.crt
update-ca-certificates
```

В файле `config.php`:
```php
const MAX_SSL_VERIFY = true;
```

### 2.2. Входящие Webhook-запросы (MAX API ➡️ сервер бота)
Сервер бота должен быть доступен по защищенному протоколу HTTPS. Подходят сертификаты от любых признанных центров сертификации, включая **Let's Encrypt** и сертификаты Минцифры.

---

## 3. Типы входящих событий (Updates)

Мессенджер MAX отправляет события на Webhook в виде JSON-объектов. Обработчик `bot_handler.php` обрабатывает следующие типы:

### 3.1. `message_created` (Новое сообщение)
Приходит, когда пользователь отправляет боту текстовое сообщение или файл.
```json
{
  "update_id": 1234567,
  "update_type": "message_created",
  "message": {
    "sender": {
      "user_id": 123456789,
      "name": "Иван Иванов",
      "username": "ivan_max"
    },
    "recipient": {
      "chat_id": null,
      "chat_type": "dialog"
    },
    "body": {
      "mid": "msg_0194...",
      "text": "Продам велосипед 89991234567",
      "attachments": []
    }
  }
}
```

### 3.2. `message_callback` (Нажатие inline-кнопки)
Приходит при нажатии пользователем кнопки с типом `callback`.
```json
{
  "update_id": 1234568,
  "update_type": "message_callback",
  "callback": {
    "callback_id": "cb_0194...",
    "payload": "btn_new_ad",
    "user": {
      "user_id": 123456789,
      "name": "Иван Иванов"
    }
  }
}
```

### 3.3. `bot_added` / `bot_admin_permissions_changed`
Приходит при добавлении бота в канал или групповой чат, а также при изменении его прав администратора.
```json
{
  "update_id": 1234569,
  "update_type": "bot_added",
  "chat_id": -10000000000000,
  "is_channel": true,
  "is_admin": true,
  "user": {
    "user_id": 123456789
  }
}
```

---

## 4. Облачные медиафайлы (Attachments)

### 4.1. Входящие медиа от пользователя
Когда пользователь отправляет фотографию через скрепку, в объекте `body.attachments` передается:
```json
{
  "type": "image",
  "payload": {
    "token": "0194a2b3-c4d5-7e8f-9012-3456789abcde",
    "url": "https://media.max.ru/images/..."
  }
}
```
> **Архитектурный принцип:** Бот не скачивает файл на диск сервера. Значение `payload.token` сохраняется в таблицу `base_photo_baraholka` и используется повторно для всех исходящих отправок.

### 4.2. Исходящая сетка медиафайлов
При отправке предпросмотра, карточки администратора или поста в канал массив токенов упаковывается во вложения сообщения:
```json
{
  "text": "Текст объявления с контактами",
  "format": "html",
  "attachments": [
    {
      "type": "image",
      "payload": { "token": "0194a2b3-c4d5-7e8f-9012-3456789abcde" }
    },
    {
      "type": "image",
      "payload": { "token": "0194f5e6-a7b8-9c0d-1234-567890abcdef" }
    }
  ]
}
```
Клиент MAX автоматически группирует эти вложения в привлекательную плитку (галерею).

---

## 5. Формат интерактивных клавиатур

Клавиатура передается отдельным элементом в массиве `attachments` сообщения:

```json
{
  "type": "inline_keyboard",
  "payload": {
    "buttons": [
      [
        { "type": "callback", "text": "📝 Подать объявление", "payload": "btn_new_ad" }
      ],
      [
        { "type": "callback", "text": "📋 Мои объявления", "payload": "btn_my_ads" },
        { "type": "callback", "text": "📖 Правила", "payload": "btn_rules" }
      ]
    ]
  }
}
```

### Поддерживаемые типы кнопок:
1. **`callback`** — возвращает серверу событие `message_callback` с указанным `payload`.
2. **`link`** — открывает внешнюю веб-ссылку (`"url": "https://..."`).
3. **`request_contact`** — запрашивает передачу номера телефона пользователя.

---

## 6. Ответ на callback-запросы (`POST /answers`)

При получении события `message_callback` бот обязан подтвердить получение запроса через вызов:
`POST /answers?callback_id=<CALLBACK_ID>`

Тело запроса:
```json
{
  "notification": "Объявление #42 отправлено на модерацию!"
}
```
* **Назначение:** снимает индикатор загрузки с кнопки на устройстве пользователя.
* При передаче `notification` мессенджер показывает пользователю нативное всплывающее toast-уведомление поверх экрана.

### 6.1. Паттерн One-Click Submission и удаление клавиатуры
В отличие от классических ботов, где кнопки остаются активными в истории чата, в MAX API используется следующий паттерн:
1. При нажатии inline-кнопки (`message_callback`) из тела запроса извлекается идентификатор сообщения:
   `$msgId = $callback['message']['body']['mid'] ?? $update['message']['body']['mid'] ?? $callback['message_id'] ?? null;`
2. Для нейтрализации повторных кликов вызывается `PUT /messages?message_id=<MID>` (`editMessage`) с передачей **пустого массива кнопок** (`keyboard: []`).
3. Мессенджер MAX полностью удаляет вложение `inline_keyboard` из сообщения, отображая обновленный текст без кнопок.
4. Дополнительно на бэкенде действует проверка статусов в БД (`moder`, `post`), которая отклоняет любые запоздалые или повторные клики.

---

## 7. Методы клиента `MaxApiClient` (`classes/MaxApiClient.php`)

| PHP Метод | HTTP Запрос | Описание |
|---|---|---|
| `getMe(): array` | `GET /me` | Получение информации о боте (ID, никнейм, имя) |
| `subscribeWebhook($url, $types, $secret): array` | `POST /subscriptions` | Регистрация боевого URL вебхука |
| `getSubscriptions(): array` | `GET /subscriptions` | Просмотр списка активных подписок вебхука |
| `deleteSubscriptions($url): array` | `DELETE /subscriptions` | Удаление подписки вебхука |
| `setMyCommands($commands): array` | `POST /commands` | Установка меню команд бота в мессенджере |
| `sendToUser($userId, $text, $kbd, $att): array` | `POST /messages?user_id=...` | Отправка сообщения в личный диалог с пользователем |
| `sendToChat($chatId, $text, $kbd, $att): array` | `POST /messages?chat_id=...` | Отправка сообщения в канал или групповой чат |
| `sendMessage($target, $text, $kbd, $att): array` | `POST /messages` | Универсальный роутер отправки (пользователь или канал) |
| `sendContact($target, $text, $contactId, $name, $kbd): array` | `POST /messages` (вложение `contact`) | Отправка нативной карточки контакта продавца для прямого диалога в MAX |
| `editMessage($messageId, $text, $kbd, $att): array` | `PUT /messages?message_id=...` | Редактирование текста, вложений и клавиатуры ранее отправленного сообщения |
| `deleteMessage($messageId): array` | `DELETE /messages?message_id=...` | Удаление сообщения в диалоге, группе или канале по его ID (`mid`) |
| `getComment($postId, $commentId): array` | `GET /messages/{messageId}/comments/{commentId}` | Получение информации о комментарии и его авторе (объект `sender`) |
| `deleteComment($postId, $commentId): array` | `DELETE /messages/{messageId}/comments?comment_id=...` | Удаление комментария к посту в канале |
| `sendAnswer($callbackId, $text): array` | `POST /answers?callback_id=...` | Подтверждение нажатия callback-кнопки |
| `uploadFile($filePath, $type): ?string` | `POST /uploads` + multipart | Загрузка локального файла с диска на серверы MAX |

---

## 8. Диплинки и передача контактов (`type: contact`)

### 8.1. Механизм диплинков ботов в MAX
Формат ссылки для открытия бота с контекстным параметром:
`https://max.ru/<bot_name>?start=<payload>`

Пример использования:
* В посте канала слово «Автор» ссылается на: `https://max.ru/your_bot_name?start=author_42`.
* При переходе бот получает команду `/start author_42` или событие `bot_started` с payload `author_42`.
* В блоке «Правила» ссылка «Написать админу» при отсутствии никнейма ссылается на: `https://max.ru/your_bot_name?start=admin`.
* При переходе бот перехватывает `/start admin` и отправляет нативную карточку контакта администратора с кнопкой «Написать».

### 8.2. Вложение типа `contact`
MAX API позволяет отправлять карточку контакта в диалог с пользователем:
```json
{
  "text": "Контакт продавца по объявлению #42:",
  "attachments": [
    {
      "type": "contact",
      "payload": {
        "name": "Продавец (#42)",
        "contact_id": "123456789"
      }
    }
  ]
}
```
* **UX преимущество:** Клиент MAX отображает карточку с кнопкой «Написать». Диалог открывается напрямую, покупателю не нужно сохранять телефон продавца в телефонную книгу.

---

## 9. Удаление сообщений и модерация комментариев

### 9.1. Метод `DELETE /messages` (для сообщений в чатах и диалогах)
Для удаления обычных сообщений в диалогах или группах:
`DELETE /messages?message_id=<MID>` (опционально `&chat_id=<CHAT_ID>`)

### 9.2. Метод `DELETE /messages/{messageId}/comments` (для комментариев в канале)
Официальная спецификация MAX API ([dev.max.ru/docs-api/methods/DELETE/messages/-messageId-/comments](https://dev.max.ru/docs-api/methods/DELETE/messages/-messageId-/comments)):
Для удаления комментария к посту в канале используется специализированный эндпоинт:
`DELETE /messages/{messageId}/comments?comment_id={comment_id}`
где:
- `{messageId}` (в пути URL): идентификатор поста (`post_id` из события `comment_created`);
- `comment_id` (query параметр): уникальный идентификатор удаляемого комментария (`mid`).

В PHP-клиенте:
```php
$res = $maxClient->deleteComment($postId, $commentId);
// При успехе возвращает $res['ok'] === true или $res['data']['success'] === true
```

### 9.3. События комментариев из каналов
Подписка Webhook: `update_types: ["comment_created", "comment_removed", "comment_edited"]`.
Когда подписчик оставляет комментарий к посту в канале:
1. Сервер MAX передает событие `comment_created`:
   - `recipient.chat_id`: идентификатор канала (например, `-10000000000001`).
   - `recipient.post_id`: идентификатор поста (`mid` опубликованного поста).
   - `body.mid`: уникальный идентификатор комментария (`mid`).
   - `body.text`: текст комментария.
   - `url`: прямая веб-ссылка на комментарий в канале.
2. **Требования к правам бота:**
   - Бот должен состоять в целевом канале в статусе **Администратора** с правами на публикацию и удаление постов (`read_all_messages`, `write`, `delete`).

### 9.4. Получение данных об авторе комментария (`GET /messages/{postId}/comments/{commentId}`)
В событии `comment_created` объект `sender` отсутствует. Для идентификации нарушителя используется вызов:
`GET /messages/{postId}/comments/{commentId}`

В PHP-клиенте:
```php
$info = $maxClient->getComment($postId, $commentId);
$sender = $info['data']['sender'] ?? [];
$userId = $sender['user_id'] ?? null;
$name   = $sender['name'] ?? null;
```
> **Внимание к порядку вызова:** Запрос информации об авторе необходимо выполнять **строго до** вызова `deleteComment`. После удаления комментария сервер возвращает ошибку `404: Comment not found`.

---

## 10. Управление закрепленными сообщениями в чатах и каналах (Pinning)

Платформа MAX поддерживает закрепление сообщения в верхней плашке чата или канала.

### 10.1. Закрепление сообщения (`PUT /chats/{chatId}/pin`)
Закрепляет ранее опубликованное сообщение по его `message_id` (`mid`).

* **HTTP-метод:** `PUT`
* **URL:** `https://platform-api2.max.ru/chats/{chatId}/pin`
* **Заголовки:**
  - `Authorization: <MAX_BOT_TOKEN>`
  - `Content-Type: application/json`
* **Тело запроса (JSON):**
  ```json
  {
    "message_id": "0194a2b3-c4d5-7e8f-9012-3456789abcde"
  }
  ```
* **Ответ при успехе (HTTP 200 OK):**
  ```json
  {
    "ok": true,
    "result": true
  }
  ```

### 10.2. Снятие закрепления (`DELETE /chats/{chatId}/pin`)
Открепляет текущее закрепленное сообщение в чате или канале.

* **HTTP-метод:** `DELETE`
* **URL:** `https://platform-api2.max.ru/chats/{chatId}/pin`
* **Заголовки:**
  - `Authorization: <MAX_BOT_TOKEN>`
* **Ответ при успехе (HTTP 200 OK):**
  ```json
  {
    "ok": true,
    "result": true
  }
  ```

---

## 11. Паттерн асинхронного Loading State и очистки клавиатуры (Задача 23)

### 11.1. Проблема повторных кликов в мессенджере MAX
При выполнении ресурсоемких бэкенд-операций (например, вызов Vision LLM с анализом нескольких фото и обращение по MCP JSON-RPC к платежному шлюзу ЮKassa) ответ формируется в течение **3–8 секунд**. Если после нажатия callback-кнопки сообщение в чате не редактируется, пользователь видит активные кнопки, считает, что действие не выполнено, и совершает повторные клики.

### 11.2. Решение: Немедленный сброс клавиатуры через `editMessage`
Для устранения дефекта в MAX API применяется двухфазное редактирование сообщения:

1. **Фаза 1 (Мгновенный Loading State):**
   - Бот мгновенно гасит спиннер нажатия через `POST /answers` (`sendAnswer($callbackId)`);
   - Бот отправляет `PUT /messages?message_id=<MID>` (`editMessage`) с новым текстом ожидания и **пустым массивом кнопок** (`keyboard: []`):
     ```php
     $maxClient->sendAnswer($callbackId);
     $maxClient->editMessage($msgId, "⏳ <b>Проверка объявления и подготовка счета...</b>", []);
     ```
   - Мессенджер MAX полностью удаляет объект `inline_keyboard` из `attachments` сообщения. Повторный клик становится физически невозможен.

2. **Фаза 2 (Динамическое отображение результата):**
   - После завершения анализа и формирования счета бот повторно вызывает `editMessage`:
     ```php
     $maxClient->editMessage($msgId, $payPrompt, $payKeyboard);
     ```
   - В сообщение возвращается новая клавиатура со ссылкой на оплату СБП (`open_url`), проверкой платежа (`check_pin_pay_{id}`) и отказом (`cancel_pin_{id}`).





