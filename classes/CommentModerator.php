<?php
/**
 * classes/CommentModerator.php — Сервис автомодерации комментариев и сообщений в канале MAX
 *
 * Реализует:
 * - Загрузку словаря из config/moderation_words.php (или config/moderation_words.sample.php).
 * - Anti-Bypass Normalizer: очистка разделителей, транслита, визуальных дублей (гомоглифов) и повторов букв.
 * - Защиту от ложных срабатываний (Whitelist: безопасные термины и контекстные исключения).
 * - Категоризированный словарь запрещенных тем и слов.
 */

class CommentModerator {
    public const CATEGORY_USER_BLACKLIST = 'user_blacklist';
    public const CATEGORY_PROFANITY      = 'profanity';
    public const CATEGORY_DRUGS          = 'drugs';
    public const CATEGORY_EXTREMISM      = 'extremism';
    public const CATEGORY_ILLEGAL_GOODS  = 'illegal_goods';
    public const CATEGORY_SCAM           = 'scam';

    public const CATEGORY_TITLES = [
        self::CATEGORY_USER_BLACKLIST => 'Стоп-слова владельца',
        self::CATEGORY_PROFANITY      => 'Ненормативная лексика',
        self::CATEGORY_DRUGS          => 'Запрещенные вещества и спам',
        self::CATEGORY_EXTREMISM      => 'Экстремизм и призывы к насилию',
        self::CATEGORY_ILLEGAL_GOODS  => 'Запрещенные товары и поддельные документы',
        self::CATEGORY_SCAM           => 'Мошенничество / Запрещенные услуги',
    ];

    private static ?array $dictionaryCache = null;

    /**
     * Загрузка словаря модерации: config/moderation_words.php (приоритет) -> config/moderation_words.sample.php
     */
    public static function getDictionary(bool $forceReload = false): array {
        if (self::$dictionaryCache !== null && !$forceReload) {
            return self::$dictionaryCache;
        }

        $customFile = __DIR__ . '/../config/moderation_words.php';
        $sampleFile = __DIR__ . '/../config/moderation_words.sample.php';
        $targetFile = file_exists($customFile) ? $customFile : $sampleFile;

        if (file_exists($targetFile)) {
            $loaded = require $targetFile;
            if (is_array($loaded)) {
                self::$dictionaryCache = $loaded;
                return self::$dictionaryCache;
            }
        }

        self::$dictionaryCache = ['categories' => [], 'whitelist' => []];
        return self::$dictionaryCache;
    }

    /**
     * Основная проверка сообщения на запрещенный контент
     *
     * @param string $text Исходный текст сообщения
     * @return array|null Массив с данными нарушения или null, если нарушений нет
     */
    public static function check(string $text): ?array {
        $raw = trim($text);
        if ($raw === '') {
            return null;
        }

        $normalized = self::normalizeText($raw);
        $lowerRaw   = mb_strtolower($raw, 'UTF-8');
        $dict       = self::getDictionary();
        $categories = $dict['categories'] ?? [];

        $orderedCategories = [
            self::CATEGORY_USER_BLACKLIST,
            self::CATEGORY_PROFANITY,
            self::CATEGORY_DRUGS,
            self::CATEGORY_EXTREMISM,
            self::CATEGORY_ILLEGAL_GOODS,
            self::CATEGORY_SCAM,
        ];

        foreach ($orderedCategories as $category) {
            $rules = $categories[$category] ?? [];
            if (!is_array($rules)) {
                continue;
            }
            $verdict = self::matchCategoryRules($category, $rules, $raw, $normalized, $lowerRaw);
            if ($verdict !== null) {
                return $verdict;
            }
        }

        return null;
    }

    /**
     * Проверка правил одной категории словаря
     */
    private static function matchCategoryRules(
        string $category,
        array $rules,
        string $raw,
        string $normalized,
        string $lowerRaw
    ): ?array {
        foreach ($rules as $rule) {
            $pattern = $rule['pattern'] ?? '';
            if ($pattern === '') {
                continue;
            }

            if (preg_match($pattern, $normalized, $m) || preg_match($pattern, $lowerRaw, $m)) {
                $matchedWord = trim((string)($m[0] ?? ($rule['default_word'] ?? $category)));

                // Индивидуальный whitelist слов-исключений (защита созвучных корней)
                if (!empty($rule['whitelist_words']) && preg_match($rule['whitelist_words'], $matchedWord)) {
                    continue;
                }

                // Контекстный whitelist для правила
                if (!empty($rule['whitelist_context'])) {
                    $ctxPattern = $rule['whitelist_context'];
                    if (preg_match($ctxPattern, $raw) || preg_match($ctxPattern, $normalized)) {
                        continue;
                    }
                }

                return [
                    'is_forbidden'    => true,
                    'category'        => $category,
                    'category_title'  => self::CATEGORY_TITLES[$category] ?? $category,
                    'matched_word'    => $matchedWord,
                    'matched_pattern' => $pattern,
                ];
            }
        }

        return null;
    }

    /**
     * Нормализация текста для выявления попыток обхода фильтров:
     * - Перевод в нижний регистр UTF-8
     * - Удаление скрытых и zero-width символов
     * - Подстановка цифр-заменителей в словах (0->о, 3->з, 4->ч, 1->и, 6->б, @->а, $->с)
     * - Замена визуально похожих латинских символов на кириллицу (гомоглифы)
     * - Удаление внутрисловных разделителей (точки, звездочки, подчеркивания)
     * - Схлопывание разряженных букв («с т о п» -> «стоп»)
     * - Схлопывание 2+ одинаковых подряд идущих букв («стооооп» -> «стоп»)
     *
     * @param string $text
     * @return string
     */
    public static function normalizeText(string $text): string {
        $res = mb_strtolower($text, 'UTF-8');

        // Удаление невидимых/zero-width символов
        $res = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{00AD}]/u', '', $res);

        // Замена цифр и спецсимволов внутри слов на буквы
        $res = preg_replace_callback('/\b(?:\p{L}+[\d@$]+|[\d@$]+\p{L}+)[\p{L}\d@$]*\b/u', function ($matches) {
            $table = [
                '0' => 'о',
                '1' => 'и',
                '3' => 'з',
                '4' => 'ч',
                '6' => 'б',
                '@' => 'а',
                '$' => 'с',
            ];
            return strtr($matches[0], $table);
        }, $res);

        // Замена латинских гомоглифов на кириллицу
        $homoglyphs = [
            'a' => 'а',
            'b' => 'в',
            'c' => 'с',
            'e' => 'е',
            'k' => 'к',
            'm' => 'м',
            'h' => 'н',
            'o' => 'о',
            'p' => 'р',
            't' => 'т',
            'x' => 'х',
            'y' => 'у',
        ];

        // Заменяем гомоглифы в словах с кириллицей или смешанных
        $res = preg_replace_callback('/\b[\p{L}\d_\-.*]+\b/u', function ($matches) use ($homoglyphs) {
            $word = $matches[0];
            // Если в слове есть кириллица или знаки препинания (например, c.т.o.п), заменяем гомоглифы
            if (preg_match('/[\p{Cyrillic}]/u', $word) || preg_match('/[.*_\-]/u', $word)) {
                return strtr($word, $homoglyphs);
            }
            return $word;
        }, $res);

        // Удаление знаков препинания внутри слов между буквами (с.т.о.п, д_е_м_о, с*ов*о)
        $res = preg_replace('/(?<=\p{L})[.\-_*~`\'"\/\\\\^#&|]+(?=\p{L})/u', '', $res);

        // Схлопывание разряженных букв, разделенных пробелами («с т о п с л о в о» -> «стопслово»)
        $res = preg_replace_callback('/\b(?:\p{L}\s+){2,}\p{L}\b/u', function ($matches) {
            return preg_replace('/\s+/u', '', $matches[0]);
        }, $res);

        // Схлопывание повторяющихся подряд одинаковых букв («стоооопслово» -> «стопслово»)
        $res = preg_replace('/(\p{L})\1+/u', '$1', $res);

        return $res;
    }

    /**
     * Проверка общего белого списка исключений (для предотвращения ложных срабатываний)
     *
     * @param string $rawText Исходный текст
     * @param string $normalizedText Нормализованный текст
     * @return bool
     */
    public static function isWhitelisted(string $rawText, string $normalizedText): bool {
        $dict = self::getDictionary();
        $wl = $dict['whitelist'] ?? [];

        $safeContextPattern = $wl['safe_context_pattern'] ?? '';
        if ($safeContextPattern !== '' && (preg_match($safeContextPattern, $rawText) || preg_match($safeContextPattern, $normalizedText))) {
            return true;
        }

        $safeWordsPattern = $wl['safe_words_pattern'] ?? '/\b(?:страхован\w*|страховк\w*|страховой|колебан\w*|потребова\w*|хлеб\w*)\b/ui';
        $hardBlockPattern = $wl['hard_block_pattern'] ?? '';

        if ($safeWordsPattern !== '' && preg_match($safeWordsPattern, $rawText)) {
            if ($hardBlockPattern === '' || !preg_match($hardBlockPattern, $normalizedText)) {
                return true;
            }
        }

        return false;
    }
}
