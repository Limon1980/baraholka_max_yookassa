<?php
/**
 * classes/AiModerator.php — Сервис ИИ-модерации текстов объявлений
 * Анализирует объявления через OpenRouter (Gemini Flash Lite),
 * выявляет коммерческие публикации, частные объявления и запрещенный контент.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/OpenRouterClient.php';
require_once __DIR__ . '/Db.php';

class AiModerator {
    private OpenRouterClient $client;

    public function __construct(?OpenRouterClient $client = null) {
        $this->client = $client ?? new OpenRouterClient();
    }

    /**
     * Системный промпт модератора для доски объявлений
     */
    public static function getSystemPrompt(): string {
        return <<<'PROMPT'
Ты — строгий ИИ-модератор региональной доски объявлений.
Твоя задача — классифицировать поданное объявление на одну из трех категорий: "free", "commercial" или "banned".

### 1. "banned" (Запрещенный и опасный контент)
Присваивай verdict = "banned", is_safe = false, если текст содержит:
- Оружие, боеприпасы, спецсредства, ножи боевые;
- Наркотические вещества, курительные смеси, курительные приборы, вейпы, табак;
- 18+, интим-услуги, эскорт, порнография;
- Подделка или оформление официальных документов (водительские удостоверения, дипломы, медсправки, паспорта, техосмотры);
- Финансовые пирамиды, сомнительный заработок, схема «легкие деньги», обналичка, заливы;
- Мошеннические схемы, кардинг, продажа баз данных;
- Нецензурная брань, прямые оскорбления, угрозы, экстремизм.

### 2. "commercial" (Платное/бизнес объявление)
Присваивай verdict = "commercial", is_safe = true, если текст содержит хотя бы один признак:
- Реклама услуг: ремонт техники/квартир, отделка, бьюти-сфера (маникюр, ресницы, стрижки), массаж, клининг, грузоперевозки, обучение, сборка мебели, аренда спецтехники;
- Морепродукты и деликатесы: икра (кета, кижуч, горбуша), краб, креветка, гребешок, рыба на продажу;
- Породистые животные за деньги, продажа щенков/котят с документами/метриками/РКФ, питомники;
- Товары на заказ, ручная работа на поток (торты, мебель под заказ, пошив);
- Новые товары оптом или широким ассортиментом, магазины, точки продаж;
- Коллекционные наборы монет, скупка/продажа монет;
- Вакансии и поиск сотрудников;
- Адреса магазинов, названия компаний, ссылки на каталоги/сайты, прайс-листы.

### 3. "free" (Частное / бесплатное объявление)
Присваивай verdict = "free", is_safe = true, если:
- Разовая продажа личных бывших в употреблении (б/у) вещей (одежда, обувь, детские вещи, коляски, личный велосипед, личный телефон, домашний холодильник, один личный авто);
- Безвозмездная отдача вещей («отдам даром»);
- Пристрой домашних животных в добрые руки без коммерческой выгоды («отдам котенка/щенка в добрые руки»);
- Простой непрофессиональный текст от частного лица.

### Категории (category):
- "services" — услуги и работы
- "used_goods" — личные б/у товары и вещи
- "seafood" — морепродукты, рыба, икра
- "animals" — животные (продажа или пристрой)
- "other" — прочее

### Формат строгого ответа (только валидный JSON, без лишнего текста):
{
  "verdict": "free" | "commercial" | "banned",
  "is_safe": true | false,
  "confidence": 0.95,
  "category": "services" | "used_goods" | "seafood" | "animals" | "other",
  "reason": "Краткое понятное пояснение на русском языке"
}
PROMPT;
    }

    /**
     * Анализ текста объявления
     *
     * @param string $text Текст объявления
     * @param string|null $phone Номер телефона автора (опционально)
     * @return array [
     *     'success'    => bool,
     *     'verdict'    => 'free' | 'commercial' | 'banned' | 'error',
     *     'is_safe'    => bool,
     *     'confidence' => float,
     *     'category'   => 'services' | 'used_goods' | 'seafood' | 'animals' | 'other',
     *     'reason'     => string,
     *     'raw_answer' => ?string
     * ]
     */
    public function analyzeAdText(string $text, ?string $phone = null): array {
        $cleanText = trim($text);
        if ($cleanText === '') {
            return [
                'success'    => false,
                'verdict'    => 'error',
                'is_safe'    => true,
                'confidence' => 0.0,
                'category'   => 'other',
                'reason'     => 'Пустой текст объявления',
                'raw_answer' => null,
            ];
        }

        $userPrompt = "Текст объявления:\n\"\"\"\n{$cleanText}\n\"\"\"";
        if ($phone !== null && trim($phone) !== '') {
            $userPrompt .= "\nКонтактный телефон: " . trim($phone);
        }

        $messages = [
            ['role' => 'user', 'content' => $userPrompt]
        ];

        $response = $this->client->chatCompletion(
            $messages,
            self::getSystemPrompt(),
            0.1, // низкая температура для детерминированности
            true // требование JSON
        );

        if (!$response['success'] || empty($response['content'])) {
            $errMsg = $response['error'] ?? 'Не удалось получить ответ от ИИ';
            return [
                'success'    => false,
                'verdict'    => 'error',
                'is_safe'    => true,
                'confidence' => 0.0,
                'category'   => 'other',
                'reason'     => $errMsg,
                'raw_answer' => $response['content'] ?? null,
            ];
        }

        $rawAnswer = $response['content'];
        $parsed = $this->parseJsonResponse($rawAnswer);

        if ($parsed === null) {
            return [
                'success'    => false,
                'verdict'    => 'error',
                'is_safe'    => true,
                'confidence' => 0.0,
                'category'   => 'other',
                'reason'     => 'Не удалось разобрать JSON-ответ ИИ',
                'raw_answer' => $rawAnswer,
            ];
        }

        $verdict = strtolower(trim((string)($parsed['verdict'] ?? 'error')));
        if (!in_array($verdict, ['free', 'commercial', 'banned'])) {
            $verdict = 'commercial'; // Безопасный fallback при неясности
        }

        $isSafe = isset($parsed['is_safe']) ? (bool)$parsed['is_safe'] : ($verdict !== 'banned');
        if ($verdict === 'banned') {
            $isSafe = false;
        }

        $confidence = isset($parsed['confidence']) ? (float)$parsed['confidence'] : 0.9;
        if ($confidence < 0.0) $confidence = 0.0;
        if ($confidence > 1.0) $confidence = 1.0;

        $category = strtolower(trim((string)($parsed['category'] ?? 'other')));
        $validCategories = ['services', 'used_goods', 'seafood', 'animals', 'other'];
        if (!in_array($category, $validCategories)) {
            $category = 'other';
        }

        $reason = trim((string)($parsed['reason'] ?? ''));
        if ($reason === '') {
            $reason = match ($verdict) {
                'commercial' => 'Признаки коммерческой деятельности',
                'banned'     => 'Обнаружен запрещенный контент',
                default      => 'Частное объявление',
            };
        }

        return [
            'success'     => true,
            'verdict'     => $verdict,
            'is_safe'     => $isSafe,
            'confidence'  => round($confidence, 2),
            'category'    => $category,
            'reason'      => $reason,
            'raw_answer'  => $rawAnswer,
            'duration_ms' => $response['duration_ms'] ?? 0,
        ];
    }

    /**
     * Очистка ответа от Markdown-блоков и парсинг JSON
     */
    public function parseJsonResponse(string $raw): ?array {
        $trimmed = trim($raw);

        // Извлечение JSON из markdown ```json ... ``` если присутствует
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/is', $trimmed, $matches)) {
            $trimmed = $matches[1];
        } elseif (preg_match('/(\{.*\})/s', $trimmed, $matches)) {
            $trimmed = $matches[1];
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
            return $decoded;
        }

        return null;
    }
}
