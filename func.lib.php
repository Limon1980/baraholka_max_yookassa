<?php
/**
 * Вспомогательные функции для валидации, форматирования текста и телефонов
 */

require_once __DIR__ . '/keyboard.php';
require_once __DIR__ . '/classes/MaxApiClient.php';

/**
 * Логирование сообщений в файл
 */
function maxLog(string $message, string $fileName = 'bot.log'): void {
    $dir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/logs/';
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }
    $time = date('Y-m-d H:i:s');
    @file_put_contents($dir . $fileName, "[{$time}] {$message}\n", FILE_APPEND);
}

/**
 * Очистка и экранирование спецсимволов
 */
function FormChars($p1): string {
    return htmlspecialchars(trim((string)$p1), ENT_QUOTES, 'UTF-8');
}

/**
 * Красивое форматирование телефонного номера: +7 914 706-01-87
 *
 * @param string|null $phone
 * @return string
 */
function format_phone_pretty(?string $phone): string {
    if (empty($phone)) {
        return '';
    }
    $digits = preg_replace('/\D+/', '', $phone);
    if (strlen($digits) >= 10) {
        $d = substr($digits, -10);
        $nbsp = "\u{00A0}";
        return '+7' . $nbsp . substr($d, 0, 3) . $nbsp . substr($d, 3, 3) . '-' . substr($d, 6, 2) . '-' . substr($d, 8, 2);
    }
    return $phone;
}

/**
 * Извлечение и нормализация телефонного номера из строки
 *
 * @param string $text
 * @return string|null Нормализованный номер в формате +7XXXXXXXXXX или null
 */
function get_phone(string $text): ?string {
    $text = strip_tags($text);

    // Строгий паттерн поиска номеров:
    // Ветка 1 (11 цифр): +7/8 и 10 цифр
    // Ветка 2 (10 цифр): мобильные DEF-коды строго с цифры 9 (9XX)
    // Обязательные границы: (?<!\d) в начале и (?!\d) в конце, исключающие коллизии с ценами/числами
    $pattern = '/(?<!\d)(?:(?:\+?7|8)[\s\-\(\)\.]*([0-9]{3})[\s\-\(\)\.]*([0-9]{3})[\s\-\(\)\.]*([0-9]{2})[\s\-\(\)\.]*([0-9]{2})|\(?([9][0-9]{2})\)?[\s\-\(\)\.]*([0-9]{3})[\s\-\(\)\.]*([0-9]{2})[\s\-\(\)\.]*([0-9]{2}))(?!\d)/iu';

    if (preg_match($pattern, $text, $m)) {
        if (!empty($m[1])) {
            return '+7' . $m[1] . $m[2] . $m[3] . $m[4];
        } elseif (!empty($m[5])) {
            return '+7' . $m[5] . $m[6] . $m[7] . $m[8];
        }
    }

    return null;
}

/**
 * Замена найденных номеров телефонов в тексте на нормализованный валидный вид (+7 914 706-01-87)
 */
function cat_phone(string $text): string {
    // Паттерн поиска номера с опциональным префиксом («тел», «тел.», «тел:», «т.», «т», «контакт:»)
    $pattern = '/(?:(?<prefix>\b(?:тел(?:ефон)?|контакт(?:ы)?)\b\.?:?|\bт[\.:]?)\s*)?(?<phone>(?<!\d)(?:(?:\+?7|8)[\s\-\(\)\.]*[0-9]{3}[\s\-\(\)\.]*[0-9]{3}[\s\-\(\)\.]*[0-9]{2}[\s\-\(\)\.]*[0-9]{2}|\(?9[0-9]{2}\)?[\s\-\(\)\.]*[0-9]{3}[\s\-\(\)\.]*[0-9]{2}[\s\-\(\)\.]*[0-9]{2})(?!\d))/iu';

    return preg_replace_callback($pattern, function ($matches) {
        $extracted = get_phone($matches['phone']);
        if ($extracted !== null) {
            $pretty = format_phone_pretty($extracted);
            if (!empty($matches['prefix'])) {
                return 'тел.' . "\u{00A0}" . $pretty;
            }
            return $pretty;
        }
        return $matches[0];
    }, $text);
}

/**
 * Формирование ссылки на профиль автора в мессенджере MAX
 *
 * Приоритеты:
 * 1. Персональная веб-ссылка автора (например https://max.ru/u/... из Настройки -> Пригласить друзей)
 * 2. Ссылка по публичному никнейму (https://max.ru/{username})
 * 3. Официальный диплинк на бота Барахолки (https://max.ru/{bot}?start=author_{id}),
 *    по которому бот выдает нативную карточку контакта для прямого диалога в MAX
 *    без сохранения номера в телефонную книгу.
 */
function getMaxUserLink(array $adInfo): string {
    $customUrl = trim($adInfo['profile_url'] ?? '');
    if (!empty($customUrl) && str_starts_with($customUrl, 'http')) {
        return $customUrl;
    }

    $username = trim($adInfo['username'] ?? '', '@ ');
    if (!empty($username)) {
        return "https://max.ru/{$username}";
    }

    $botName = defined('MAX_BOT_NAME') && !empty(MAX_BOT_NAME) ? ltrim(MAX_BOT_NAME, '@') : 'your_bot_name';
    $adId = (int)($adInfo['id'] ?? 0);
    if ($adId > 0) {
        return "https://max.ru/{$botName}?start=author_{$adId}";
    }

    $chatId = trim((string)($adInfo['chat_id'] ?? ''));
    if (!empty($chatId)) {
        return "https://max.ru/{$botName}?start=author_u{$chatId}";
    }

    return '#';
}

/**
 * Проверка наличия контактов в тексте объявления (телефон, @username, ссылка)
 */
function hasContactInfo(string $text, ?string $userContact = null): bool {
    if (!empty($userContact)) {
        return true;
    }
    if (get_phone($text) !== null) {
        return true;
    }
    if (preg_match('/@[a-zA-Z0-9_]{3,}/', $text)) {
        return true;
    }
    if (preg_match('/https?:\/\//i', $text)) {
        return true;
    }
    return false;
}

/**
 * Проверка наличия контактов в объявлении (телефон, никнейм или ссылка на профиль)
 */
function validateAdContacts(?string $phone, ?string $username, ?string $text = null): array {
    $hasPhone = !empty($phone);
    $hasNick = !empty($username);
    $hasTextContact = !empty($text) && hasContactInfo($text);

    if (!$hasPhone && !$hasNick && !$hasTextContact) {
        return [
            'success' => false,
            'message' => "❌ <b>Не указаны контакты для связи!</b>\n\nВ объявлении обязательно должен быть указан номер телефона (например: <code>89991234567</code>) или у вашего аккаунта должен быть установлен никнейм.\n\nПожалуйста, начните сначала и укажите контакт в тексте объявления.",
        ];
    }

    return [
        'success' => true,
        'message' => 'Контакты корректны.',
    ];
}

/**
 * Форматирование объявления для публикации в MAX канале и предпросмотра
 *
 * 1. Имя/никнейм автора не отображаются.
 * 2. Под слово «Автор» зашита ссылка на профиль автора в MAX.
 * 3. Телефон в тексте нормализуется, снизу строка «Контакт» не дублируется.
 */
function formatChannelPost(array $adInfo): string {
    $rawText = trim($adInfo['text'] ?? '');
    $phone = trim($adInfo['phone'] ?? '');

    // Проверяем наличие телефона в тексте объявления
    $hasPhoneInText = get_phone($rawText) !== null;

    // Нормализуем телефон в самом тексте объявления
    $formattedText = cat_phone($rawText);

    // Ссылка на профиль автора в MAX (для постов из парсера не выводится)
    $isParser = (($adInfo['source_type'] ?? 'bot') === 'parser') || ((string)($adInfo['chat_id'] ?? '') === 'parser');

    $contactsBlock = [];
    // Добавляем контакт снизу ТОЛЬКО если в тексте объявления номера не было
    if (!$hasPhoneInText && !empty($phone)) {
        $contactsBlock[] = "📞 Контакт: " . format_phone_pretty($phone);
    }
    // Добавляем строку автора (только для реальных пользователей бота)
    if (!$isParser) {
        $authorUrl = getMaxUserLink($adInfo);
        $authorLine = '👤 <a href="' . htmlspecialchars($authorUrl, ENT_QUOTES, 'UTF-8') . '">Автор</a>';
        $contactsBlock[] = $authorLine;
    }

    $output = $formattedText;
    if (!empty($contactsBlock)) {
        $output .= "\n\n" . implode("\n", $contactsBlock);
    }

    $channelName = defined('MAX_CHANNEL_NAME') && !empty(MAX_CHANNEL_NAME) 
        ? ltrim(MAX_CHANNEL_NAME, '@') 
        : 'your_channel_name';
    $channelUrl = 'https://max.ru/' . $channelName;
    $output .= "\n\n📢 <a href=\"{$channelUrl}\">@{$channelName}</a>";

    return $output;
}

/**
 * Очистка текста спарсенного объявления от ссылок на канал-донор, лишних переносов
 * и аккуратная обрезка до PARSER_MAX_TEXT_LEN по границе слова/строки.
 */
function cleanParsedAdText(string $text, array $stripPatterns = []): string {
    $cleaned = str_replace(["\r\n", "\r"], "\n", $text);

    // Удаляем заданные паттерны (чужие @username, ссылки на донорский канал и т.п.)
    foreach ($stripPatterns as $pattern) {
        $pattern = trim((string)$pattern);
        if ($pattern === '') {
            continue;
        }
        $cleaned = str_ireplace($pattern, '', $cleaned);
    }

    // Удаляем лишние пробелы в строках и схлопываем более 2 пустых строк подряд
    $lines = explode("\n", $cleaned);
    $lines = array_map(static fn(string $line): string => trim(preg_replace('/[ \t]+/u', ' ', $line) ?? $line), $lines);
    $cleaned = implode("\n", $lines);
    $cleaned = preg_replace("/\n{3,}/u", "\n\n", $cleaned) ?? $cleaned;
    $cleaned = trim($cleaned);

    if ($cleaned === '') {
        return '';
    }

    $maxLen = defined('PARSER_MAX_TEXT_LEN') ? max(50, (int)PARSER_MAX_TEXT_LEN) : 970;
    if (mb_strlen($cleaned, 'UTF-8') <= $maxLen) {
        return $cleaned;
    }

    // Аккуратная обрезка по границе слова или строки
    $limit = max(1, $maxLen - 3);
    $slice = mb_substr($cleaned, 0, $limit, 'UTF-8');
    $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
    $lastNewline = mb_strrpos($slice, "\n", 0, 'UTF-8');
    $breakPos = max($lastSpace !== false ? $lastSpace : 0, $lastNewline !== false ? $lastNewline : 0);

    if ($breakPos > (int)($limit * 0.6)) {
        $slice = mb_substr($slice, 0, $breakPos, 'UTF-8');
    }

    return rtrim($slice, " \t\n\r.,;:-") . '...';
}

/**
 * Проверяет наличие внешних ссылок в очищенном тексте объявления.
 */
function hasExternalLinks(string $text): bool {
    if (trim($text) === '') {
        return false;
    }
    return (bool)preg_match(
        '/(https?:\/\/|www\.|(?:t\.me|max\.ru|vk\.com|wa\.me|ok\.ru|clck\.ru)\/)/iu',
        $text
    );
}

/**
 * Форматирование сообщения для отправки на модерацию администратору
 */
function formatAdminPost(array $adInfo, int $photoCount = 0): string {
    $adId = $adInfo['id'] ?? 0;
    $chatId = $adInfo['chat_id'] ?? '—';
    $name = trim(($adInfo['firstname'] ?? '') . ' ' . ($adInfo['lastname'] ?? ''));
    $username = !empty($adInfo['username']) ? "@{$adInfo['username']}" : 'нет';
    $phone = !empty($adInfo['phone']) ? format_phone_pretty($adInfo['phone']) : 'не указан';
    $text = $adInfo['text'] ?? '';
    $date = $adInfo['date'] ?? date('Y-m-d H:i');

    $header = "🛎 <b>НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#{$adId})</b>\n\n"
        . "👤 <b>Автор:</b> {$name} ({$username})\n"
        . "🆔 <b>ID автора:</b> <code>{$chatId}</code>\n"
        . "📞 <b>Телефон:</b> {$phone}\n"
        . "📷 <b>Фотографий:</b> {$photoCount}\n"
        . "📅 <b>Дата:</b> {$date}\n\n"
        . "📄 <b>Текст объявления:</b>\n"
        . "────────────\n"
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "\n"
        . "────────────";

    return $header;
}

/**
 * Форматирование карточки промодерированного объявления для чата администратора
 *
 * @param array  $adInfo     Данные объявления из base_baraholka
 * @param int    $photoCount  Количество фото
 * @param string $status     'approved' или 'rejected'
 * @param string $actionDate Дата действия (Y-m-d H:i:s)
 * @return string
 */
function formatAdminModeratedPost(array $adInfo, int $photoCount, string $status, string $actionDate): string {
    $adId = $adInfo['id'] ?? 0;
    $chatId = $adInfo['chat_id'] ?? '—';
    $name = trim(($adInfo['firstname'] ?? '') . ' ' . ($adInfo['lastname'] ?? ''));
    $username = !empty($adInfo['username']) ? "@{$adInfo['username']}" : 'нет';
    $phone = !empty($adInfo['phone']) ? format_phone_pretty($adInfo['phone']) : 'не указан';
    $text = $adInfo['text'] ?? '';
    $date = $adInfo['date'] ?? date('Y-m-d H:i');

    $isApproved = ($status === 'approved');
    $headerTitle = $isApproved ? "✅ <b>ОПУБЛИКОВАНО (#{$adId})</b>" : "🚫 <b>ОТКЛОНЕНО (#{$adId})</b>";
    $actionLine = $isApproved ? "🚀 <b>Опубликовано:</b> {$actionDate}" : "🛑 <b>Отклонено:</b> {$actionDate}";

    return "{$headerTitle}\n\n"
        . "👤 <b>Автор:</b> {$name} ({$username})\n"
        . "🆔 <b>ID автора:</b> <code>{$chatId}</code>\n"
        . "📞 <b>Телефон:</b> {$phone}\n"
        . "📷 <b>Фотографий:</b> {$photoCount}\n"
        . "📅 <b>Поступило:</b> {$date}\n"
        . "{$actionLine}\n\n"
        . "📄 <b>Текст объявления:</b>\n"
        . "────────────\n"
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "\n"
        . "────────────";
}

/**
 * Форматирование интерактивной карточки объявления для чата администратора
 * Статусы: moderation, queue, published, rejected
 *
 * @param array $adInfo Данные объявления из base_baraholka
 * @param int $photoCount Количество фото
 * @param string $status 'moderation' | 'queue' | 'published' | 'rejected'
 * @param int|null $queuePos Позиция в очереди (1-based)
 * @param string|null $actionDate Дата действия (публикации, отклонения и т.д.)
 * @param array|null $aiAnalysis Данные анализа ИИ (или берутся из $adInfo)
 * @param array|null $userStats Статистика активности автора ['count_3days' => int, 'count_total' => int]
 * @return string
 */
function formatAdminCardPost(
    array $adInfo,
    int $photoCount,
    string $status = 'moderation',
    ?int $queuePos = null,
    ?string $actionDate = null,
    ?array $aiAnalysis = null,
    ?array $userStats = null
): string {
    $adId = $adInfo['id'] ?? 0;
    $chatId = $adInfo['chat_id'] ?? '—';
    $name = trim(($adInfo['firstname'] ?? '') . ' ' . ($adInfo['lastname'] ?? ''));
    if (empty($name)) {
        $name = 'Пользователь';
    }
    $username = !empty($adInfo['username']) ? "@{$adInfo['username']}" : 'нет';
    $phone = !empty($adInfo['phone']) ? format_phone_pretty($adInfo['phone']) : 'не указан';
    $text = $adInfo['text'] ?? '';
    $date = $adInfo['date'] ?? date('Y-m-d H:i');
    $actionDate = $actionDate ?? date('Y-m-d H:i:s');

    // Разрешение статистики активности автора (за 3 дня / за все время)
    $stats = $userStats ?? ($adInfo['user_stats'] ?? null);

    if ($stats === null && isset($adInfo['count_3days'], $adInfo['count_total'])) {
        $stats = [
            'count_3days' => (int)$adInfo['count_3days'],
            'count_total' => (int)$adInfo['count_total'],
        ];
    } elseif ($stats === null && !empty($chatId) && $chatId !== '—' && class_exists('Db')) {
        try {
            $db = Db::getInstance();
            if ($db->isConnected()) {
                $stats = $db->getUserAdStats($chatId);
            }
        } catch (\Throwable $e) {
            $stats = null;
        }
    }

    switch ($status) {
        case 'queue':
            $posText = ($queuePos !== null && $queuePos > 0) ? " | Позиция: {$queuePos}" : '';
            $headerTitle = "📥 <b>В ОЧЕРЕДИ НА ПУБЛИКАЦИЮ (#{$adId}){$posText}</b>";
            $statusLine = "⏱ <b>В очереди:</b> {$actionDate}";
            break;

        case 'pinned':
            $pinUntil = $adInfo['pin_until'] ?? $actionDate;
            $headerTitle = "📌 <b>ОПУБЛИКОВАНО И ЗАКРЕПЛЕНО В ТОПЕ КАНАЛА (#{$adId})</b> 🌟 до {$pinUntil}";
            $statusLine = "📌 <b>Закреплен в топе:</b> до {$pinUntil}";
            break;

        case 'published':
        case 'approved':
            $publishedAt = $adInfo['published_at'] ?? $actionDate;
            $headerTitle = "✅ <b>ОПУБЛИКОВАНО В КАНАЛЕ (#{$adId})</b> 🚀 {$publishedAt}";
            $statusLine = "🚀 <b>Опубликовано:</b> {$publishedAt}";
            break;

        case 'cancelled':
            $headerTitle = "🚫 <b>ОТМЕНЕНО АВТОРОМ (#{$adId})</b> 🛑 {$actionDate}";
            $statusLine = "🛑 <b>Отменено:</b> {$actionDate}";
            break;

        case 'rejected':
            $headerTitle = "🚫 <b>ОТКЛОНЕНО / УДАЛЕНО (#{$adId})</b> 🛑 {$actionDate}";
            $statusLine = "🛑 <b>Отклонено:</b> {$actionDate}";
            break;

        case 'moderation':
        default:
            $headerTitle = "🛎 <b>НОВОЕ ОБЪЯВЛЕНИЕ НА МОДЕРАЦИЮ (#{$adId})</b>";
            $statusLine = null;
            break;
    }

    $card = "{$headerTitle}\n\n"
        . "👤 <b>Автор:</b> {$name} ({$username})\n";

    if ($stats !== null) {
        $c3days = (int)($stats['count_3days'] ?? 0);
        $cTotal = (int)($stats['count_total'] ?? 0);
        $card .= "📊 <b>Объяв.:</b> {$c3days} / {$cTotal} (3д/все)\n";
    }

    $card .= "🆔 <b>ID автора:</b> /reply_{$chatId}\n"
        . "📞 <b>Телефон:</b> {$phone}\n"
        . "📷 <b>Фотографий:</b> {$photoCount}\n"
        . "📅 <b>Дата:</b> {$date}\n";

    if ($statusLine !== null && $status !== 'published' && $status !== 'approved' && $status !== 'rejected' && $status !== 'cancelled') {
        $card .= "{$statusLine}\n";
    }

    // Блок статуса оплаты
    $payStatus = (int)($adInfo['pay_status'] ?? 0);
    $payType   = $adInfo['pay_type'] ?? '';
    $pinStatus = $adInfo['pin_status'] ?? 'none';
    $pinHours  = (int)($adInfo['pin_duration_hours'] ?? 0);
    $pinPrice  = (float)($adInfo['pin_price'] ?? 0);
    $priceVal  = defined('AD_COMMERCIAL_PRICE') ? (int)AD_COMMERCIAL_PRICE : 50;

    if ($pinStatus === 'paid' || $pinStatus === 'active') {
        $priceFmt = number_format($pinPrice, 0, '.', ' ');
        $card .= "💰 <b>Оплата:</b> 📌 <b>ОПЛАЧЕН ЗАКРЕП ({$pinHours} ч / {$priceFmt} ₽)</b>\n";
    } elseif ($pinStatus === 'pending_payment') {
        $priceFmt = number_format($pinPrice, 0, '.', ' ');
        $card .= "💰 <b>Оплата:</b> ⏳ <b>Ожидается оплата закрепа ({$pinHours} ч / {$priceFmt} ₽)</b>\n";
    } elseif ($payStatus === 1) {
        $card .= "💰 <b>Оплата:</b> ✅ Оплачено ({$priceVal} ₽, СБП/ЮKassa)\n";
    } elseif ($payType === 'commercial_cancelled' || $payType === 'cancelled' || $status === 'cancelled') {
        $card .= "💰 <b>Оплата:</b> ❌ Пользователь отменил объявление\n";
    } elseif ($payStatus === 0 && $payType === 'commercial_pending') {
        $card .= "💰 <b>Оплата:</b> ⏳ Ожидается оплата ({$priceVal} ₽, СБП отправлен автору)\n";
    }

    // Блок визуальной индикации вердикта ИИ (Advisory Mode)
    $verdict    = $aiAnalysis['verdict'] ?? ($adInfo['ai_verdict'] ?? null);
    $reason     = $aiAnalysis['reason'] ?? ($aiAnalysis['comment'] ?? ($adInfo['ai_comment'] ?? ''));
    $confidence = $aiAnalysis['confidence'] ?? ($adInfo['ai_confidence'] ?? null);

    if (!empty($verdict) && $verdict !== 'none') {
        $confPercent = ($confidence !== null && $confidence > 0)
            ? (int)round($confidence > 1 ? $confidence : $confidence * 100)
            : null;
        $confStr = $confPercent ? " (уверенность {$confPercent}%)" : '';

        if ($verdict === 'commercial') {
            $aiBlock = "🤖 <b>Вердикт ИИ (gemini-2.5-flash-lite):</b>\n"
                     . "• Тип: 💼 КОММЕРЦИЯ{$confStr}\n";
            if (!empty($reason)) {
                $aiBlock .= "• Причина: " . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . "\n";
            }
            $aiBlock .= "• Безопасность: ✅ Нарушений не выявлено";
            $card .= "\n{$aiBlock}\n";
        } elseif ($verdict === 'banned') {
            $aiBlock = "🤖 <b>Вердикт ИИ:</b>\n"
                     . "• ВНИМАНИЕ: 🚫 ЗАПРЕЩЕННЫЙ КОНТЕНТ!{$confStr}\n";
            if (!empty($reason)) {
                $aiBlock .= "• Причина: " . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8');
            }
            $card .= "\n{$aiBlock}\n";
        } elseif ($verdict === 'free') {
            $aiBlock = "🤖 <b>Вердикт ИИ:</b>\n"
                     . "• Тип: 🟢 ЧАСТНОЕ{$confStr}\n"
                     . "• Безопасность: ✅ Нарушений не выявлено";
            $card .= "\n{$aiBlock}\n";
        } elseif ($verdict === 'error') {
            $errDetail = !empty($reason) ? " (" . htmlspecialchars($reason, ENT_QUOTES, 'UTF-8') . ")" : '';
            $aiBlock = "🤖 <b>Вердикт ИИ:</b> ⚠ Ошибка проверки{$errDetail}";
            $card .= "\n{$aiBlock}\n";
        }
    }

    $card .= "\n📄 <b>Текст объявления:</b>\n"
        . "────────────\n"
        . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "\n"
        . "────────────";

    return $card;
}

/**
 * Форматирование объявления для публикации в MAX канале (устаревшая обертка для обратной совместимости)
 */
function formatMaxAdPost(string $text, string $phone = '', string $authorName = '', string $username = ''): string {
    return formatChannelPost([
        'text' => $text,
        'phone' => $phone,
        'username' => $username,
    ]);
}

/**
 * Формирование диплинк-ссылки для связи с администратором
 */
function getMaxAdminDeepLink(): string {
    $botName = defined('MAX_BOT_NAME') && !empty(MAX_BOT_NAME) ? ltrim(MAX_BOT_NAME, '@') : 'your_bot_name';
    $adminId = defined('MAX_ADMIN_USER_ID') ? (int)MAX_ADMIN_USER_ID : 0;
    if ($adminId <= 0) {
        return '#';
    }
    return "https://max.ru/{$botName}?start=admin";
}

/**
 * Возвращает суточный лимит объявлений на пользователя (0 или меньше — без ограничений)
 */
function getAdDailyLimit(): int {
    return defined('AD_DAILY_LIMIT') ? (int)AD_DAILY_LIMIT : 2;
}

/**
 * Канонический текст сообщения правил барахолки со ссылкой на администратора
 */
function getRulesMessageText(string $adminLink = ''): string {
    $contactAnchor = (!empty($adminLink) && $adminLink !== '#')
        ? '<a href="' . htmlspecialchars($adminLink, ENT_QUOTES, 'UTF-8') . '">Написать админу</a>'
        : 'Написать админу';

    $dailyLimit = getAdDailyLimit();
    $limitLine = $dailyLimit > 0
        ? "4. Лимит: не более {$dailyLimit} объявлений в сутки от одного пользователя.\n"
        : "4. Лимит: без ограничений по количеству объявлений в сутки.\n";

    return "📜 <b>Правила барахолки:</b>\n\n"
        . "1. Одно объявление — один товар или группа связанных товаров.\n"
        . "2. Обязательно указывайте реальную цену и контактные данные.\n"
        . "3. Запрещена продажа товаров и услуг, запрещенных законодательством РФ.\n"
        . $limitLine
        . "5. Все объявления проходят обязательную модерацию администратором.\n\n"
        . "💬 Связь с администрацией: " . $contactAnchor;
}

/**
 * Отправка нативной карточки контакта администратора без номера телефона
 */
function sendAdminContact(MaxApiClient $maxClient, string|int $userId): void {
    $adminId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '0';

    if (!empty($adminId) && $adminId !== '0' && (string)$userId === $adminId) {
        $maxClient->sendMessage(
            (string)$userId,
            "ℹ️ <b>Вы являетесь администратором бота.</b>",
            getMaxStartKeyboard()
        );
        return;
    }

    if (empty($adminId) || $adminId === '0') {
        $maxClient->sendMessage(
            (string)$userId,
            "⚠️ <b>Контакт администратора временно недоступен.</b>\nПожалуйста, обратитесь позже.",
            getMaxStartKeyboard()
        );
        return;
    }

    $contactTitle = "Администратор барахолки";
    $replyMsg = "👤 <b>Контакт администрации барахолки</b>\n\n"
        . "Нажмите на карточку контакта ниже, чтобы перейти в личный диалог с администратором и написать напрямую в MAX:\n"
        . "<i>(Номер телефона скрыт, добавлять контакт в записную книжку не требуется)</i>";

    $contactKeyboard = [
        [
            maxButtonCallback('🔙 В главное меню', 'btn_cancel'),
        ],
    ];

    $maxClient->sendContact((string)$userId, $replyMsg, $adminId, $contactTitle, $contactKeyboard);
}

/**
 * Определяет доступную для записи директорию для lock-файлов Cron.
 * Если основная директория недоступна для создания или записи (например, при запуске от www-data),
 * используется изолированная директория в sys_get_temp_dir() с хэшем от пути проекта.
 *
 * @param string      $primaryDir  Основная директория (например, __DIR__ . '/locks/')
 * @param string      $botRootDir  Корневая директория проекта для изоляции lock-файлов разных ботов
 * @param string|null $tempBaseDir Базовая временная директория (по умолчанию sys_get_temp_dir())
 * @return string|null Путь к директории с завершающим разделителем или null при ошибке
 */
function resolveCronLockDir(string $primaryDir, string $botRootDir = __DIR__, ?string $tempBaseDir = null): ?string {
    $normalize = static function (string $path): string {
        return rtrim($path, '/\\') . DIRECTORY_SEPARATOR;
    };

    $primary = $normalize($primaryDir);
    if (!is_dir($primary)) {
        @mkdir($primary, 0775, true);
    }
    if (is_dir($primary) && is_writable($primary)) {
        return $primary;
    }

    // Fallback в системный temp с изоляцией по хэшу пути проекта, чтобы разные боты не пересекались
    $baseTemp = $tempBaseDir !== null ? $tempBaseDir : sys_get_temp_dir();
    $botHash = substr(md5($botRootDir), 0, 12);
    $fallback = $normalize($baseTemp) . 'baraholka_locks_' . $botHash . DIRECTORY_SEPARATOR;
    if (!is_dir($fallback)) {
        @mkdir($fallback, 0775, true);
    }
    if (is_dir($fallback) && is_writable($fallback)) {
        return $fallback;
    }

    return null;
}

/**
 * Возвращает публичную ссылку на канал MAX «Анапа Барахолка».
 */
function getMaxChannelShareUrl(): string {
    $channelName = defined('MAX_CHANNEL_NAME') ? trim((string)MAX_CHANNEL_NAME) : '';
    $channelName = ltrim($channelName, '@');
    if ($channelName === '' || $channelName === 'your_channel_name') {
        $channelName = 'channel_anapa_baraholka';
    }
    return "https://max.ru/{$channelName}";
}

/**
 * Возвращает текст первого реферального сообщения (просьба переслать визитку, без URL).
 */
function getChannelReferralPromptText(): string {
    return "🚀 <b>Хотите продать быстрее?</b>\n"
        . "Чем больше в канале жителей и гостей Анапы, тем быстрее уходят товары! "
        . "Перешлите следующее сообщение знакомым, в домовые или районные чаты — так ваше объявление увидят еще больше покупателей:";
}

/**
 * Возвращает текст второго реферального сообщения (копируемая визитка канала со ссылкой, без HTML-тегов).
 */
function getChannelReferralShareText(): string {
    $url = getMaxChannelShareUrl();
    return "Барахолка Анапы в MAX — бесплатное размещение частных объявлений для жителей города и района. "
        . "Удобная и быстрая подача объявлений прямо через бота, а сам канал работает стабильно и без VPN.\n"
        . "Присоединяйтесь: {$url}";
}

/**
 * Уведомляет автора об успешной публикации объявления и (1 раз в сутки)
 * отправляет реферальную просьбу с готовой визиткой канала для пересылки.
 */
function notifyAuthorAdPublished(
    MaxApiClient $maxClient,
    Db $db,
    string|int $authorChatId,
    string $successText
): void {
    $chatIdStr = (string)$authorChatId;
    if ($chatIdStr === '') {
        return;
    }

    $sendReferral = $db->shouldSendDailyReferralPrompt($authorChatId);
    $startKb = function_exists('getMaxStartKeyboard') ? getMaxStartKeyboard() : [];

    if ($sendReferral === true) {
        $maxClient->sendMessage($chatIdStr, $successText, []);
        $maxClient->sendMessage($chatIdStr, getChannelReferralPromptText(), []);
        usleep(150000);
        $maxClient->sendMessage($chatIdStr, getChannelReferralShareText(), $startKb);
        return;
    }

    $maxClient->sendMessage($chatIdStr, $successText, $startKb);
}

