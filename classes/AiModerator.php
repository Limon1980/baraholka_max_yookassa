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
     * Мультимодальная агентская модерация безопасности и создание платежа через ЮKassa MCP
     *
     * @param string $text Текст объявления
     * @param array $photoUrls Массив URL или путей к фото объявления (Multi-image Vision)
     * @param int $adId ID объявления
     * @param int $hours Длительность закрепа в часах (6, 12, 24)
     * @param float $price Стоимость услуги
     * @param YooKassaMcpClient $mcpClient Клиент MCP ЮKassa
     * @param MaxApiClient|null $maxClient Клиент MAX API (для скачивания приватных фото)
     * @return array [
     *     'approved'         => bool,
     *     'payment_id'       => ?string,
     *     'confirmation_url' => ?string,
     *     'reason'           => string,
     *     'raw_response'     => ?array
     * ]
     */
    public function moderateAndCreatePinnedPayment(
        string $text,
        array $photoUrls,
        int $adId,
        int $hours,
        float $price,
        YooKassaMcpClient $mcpClient,
        ?MaxApiClient $maxClient = null
    ): array {
        require_once __DIR__ . '/McpDemoTracer.php';
        $tracer = McpDemoTracer::getInstance();
        $traceId = 'mcp_' . $adId . '_' . substr(md5(uniqid((string)$adId, true)), 0, 8);
        $mcpEndpoint = defined('YOOKASSA_MCP_URL') ? YOOKASSA_MCP_URL : 'https://mcp.yookassa.ru';

        // 1. Выбор модели OpenRouter (выделенная модель с поддержкой Vision и Tool Calling)
        $pinModel = defined('OPENROUTER_PIN_MODEL') && !empty(OPENROUTER_PIN_MODEL)
            ? OPENROUTER_PIN_MODEL
            : (defined('OPENROUTER_MODEL') && !empty(OPENROUTER_MODEL) ? OPENROUTER_MODEL : 'google/gemini-2.5-flash');

        $forceSbp = (!defined('YOOKASSA_TEST_MODE') || YOOKASSA_TEST_MODE !== true)
            && defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true;

        $paymentRuleInstruction = $forceSbp
            ? "ОБЯЗАТЕЛЬНО вызови инструмент create_payment с точной суммой {$price} RUB, методом оплаты СБП (payment_method_data: {\"type\": \"sbp\"}) и описанием \"Закреп объявления #{$adId} на {$hours} ч\"."
            : "ОБЯЗАТЕЛЬНО вызови инструмент create_payment с точной суммой {$price} RUB и описанием \"Закреп объявления #{$adId} на {$hours} ч\" (НЕ ограничивай способ оплаты полем payment_method_data, чтобы пользователь мог оплатить картой, СБП или другим доступным способом).";

        // 2. Системный промпт агента модерации безопасности и выставления счетов
        $systemPrompt = <<<PROMPT
Ты — автономный ИИ-модератор и агент безопасности региональной доски объявлений.
Пользователь оформляет услугу: «Платное закрепление объявления в топе канала на {$hours} часов» за {$price} рублей.

ТВОЯ ГЛАВНАЯ ЗАДАЧА:
1. Проверить текст объявления и ВСЕ прикрепленные изображения на наличие ЗАПРЕЩЕННОГО и ОПАСНОГО контента:
   - Оружие, боеприпасы, ножи боевые, взрывчатые вещества;
   - Наркотики, психотропные вещества, курительные смеси, вейпы, табак;
   - 18+, интим-услуги, порнография;
   - Подделка официальных документов (права, паспорта, дипломы, медсправки, техосмотры);
   - Финансовые пирамиды, сомнительный легкий заработок, обналичка, заливы, кардинг;
   - Мошенничество, спам, вымогательство, мат, оскорбления, экстремизм.

КРИТИЧЕСКИ ВАЖНО ПО КОММЕРЦИИ:
Коммерческий характер объявлений (услуги мастеров, ремонт, грузоперевозки, бьюти-сфера, продажа морепродуктов, реклама магазинов, прайс-листы, опт, товары под заказ) при покупке платного закрепа ПОЛНОСТЬЮ РАЗРЕШЕН И ПРИВЕТСТВУЕТСЯ! Ни в коем случае не отклоняй объявление за коммерческий характер!

ПРАВИЛА ПРИНЯТИЯ РЕШЕНИЯ:
- ЕСЛИ ОБНАРУЖЕНО НАРУШЕНИЕ БЕЗОПАСНОСТИ:
  НЕ вызывай никаких инструментов! Напиши вежливый и понятный отказ на русском языке с четким указанием причины нарушения правил.
- ЕСЛИ НАРУШЕНИЙ НЕТ (ОБЪЯВЛЕНИЕ БЕЗОПАСНО):
  {$paymentRuleInstruction}
PROMPT;

        // 3. Подготовка мультимодального контента (Multi-image Vision + Base64 fallback)
        $userContent = [
            [
                'type' => 'text',
                'text' => "Текст объявления:\n\"\"\"{$text}\"\"\"\nТариф: Закреп на {$hours} часов, Стоимость: {$price} ₽, ID объявления: #{$adId}",
            ],
        ];

        $photosTypes = [];
        foreach ($photoUrls as $url) {
            if (empty($url) || !is_string($url)) {
                continue;
            }

            // Если уже Data URI
            if (str_starts_with($url, 'data:image/')) {
                $photosTypes[] = 'base64';
                $userContent[] = [
                    'type'      => 'image_url',
                    'image_url' => ['url' => $url],
                ];
                continue;
            }

            // Проверка доступности URL снаружи
            $isDirectlyAccessible = $this->checkUrlAccessible($url);

            if ($isDirectlyAccessible) {
                $photosTypes[] = 'url';
                $userContent[] = [
                    'type'      => 'image_url',
                    'image_url' => ['url' => $url],
                ];
            } else {
                // Скачивание через MAX API и конвертация в Data URI Base64
                $binary = null;
                if ($maxClient !== null) {
                    $binary = $maxClient->downloadFileBinary($url);
                } elseif (file_exists($url)) {
                    $binary = @file_get_contents($url);
                }

                if ($binary !== null && strlen($binary) > 0) {
                    $photosTypes[] = 'base64';
                    $base64 = base64_encode($binary);
                    $dataUri = 'data:image/jpeg;base64,' . $base64;
                    $userContent[] = [
                        'type'      => 'image_url',
                        'image_url' => ['url' => $dataUri],
                    ];
                } else {
                    // Fallback: передаем исходный URL
                    $photosTypes[] = 'url';
                    $userContent[] = [
                        'type'      => 'image_url',
                        'image_url' => ['url' => $url],
                    ];
                }
            }
        }

        $messages = [
            [
                'role'    => 'user',
                'content' => $userContent,
            ],
        ];

        // 4. Получение схемы инструмента create_payment ЮKassa MCP в формате OpenAI и трассировка Discovery
        $tools = $mcpClient->getOpenRouterTools(['create_payment']);
        $discInfo = method_exists($mcpClient, 'getLastDiscoveryInfo')
            ? $mcpClient->getLastDiscoveryInfo()
            : ['source' => 'cache', 'cache_age_seconds' => 0, 'tools_count' => count($tools)];
        try {
            $tracer->logToolsDiscovery(
                $adId,
                $discInfo['source'] ?? 'cache',
                (int)($discInfo['tools_count'] ?? count($tools)),
                ['create_payment'],
                (int)($discInfo['cache_age_seconds'] ?? 0),
                $traceId,
                $mcpEndpoint
            );
        } catch (\Throwable $e) {}

        $baseSummary = [
            'ad_id'        => $adId,
            'trace_id'     => $traceId,
            'source'       => $discInfo['source'] ?? 'cache',
            'cache_age'    => (int)($discInfo['cache_age_seconds'] ?? 0),
            'total_tools'  => (int)($discInfo['tools_count'] ?? count($tools)),
            'tools_passed' => ['create_payment'],
            'model'        => $pinModel,
            'text_len'     => mb_strlen($text),
            'photos_count' => count($photosTypes),
        ];

        // 5. Вызов модели с поддержкой tools
        $response = $this->client->chatCompletion(
            $messages,
            $systemPrompt,
            0.1,
            false,
            $pinModel,
            $tools,
            'auto'
        );
        $llmDuration = (int)($response['duration_ms'] ?? 0);

        if (!$response['success']) {
            $errMsg = $response['error'] ?? 'Ошибка запроса к ИИ-модератору';
            try {
                $tracer->logAgentDecision(
                    $adId,
                    $pinModel,
                    count($photosTypes),
                    $photosTypes,
                    $llmDuration,
                    false,
                    null,
                    null,
                    $errMsg,
                    null,
                    $traceId
                );
            } catch (\Throwable $e) {}

            return [
                'approved'         => false,
                'payment_id'       => null,
                'confirmation_url' => null,
                'reason'           => $errMsg,
                'raw_response'     => $response,
                'trace_summary'    => array_merge($baseSummary, [
                    'llm_duration'   => $llmDuration,
                    'approved'       => false,
                    'refusal_reason' => $errMsg,
                    'tool_call_name' => null,
                    'tool_call_args' => null,
                    'mcp_duration'   => 0,
                    'payment_id'     => null,
                    'confirm_url'    => null,
                ]),
            ];
        }

        // 6. Анализ tool_calls
        $toolCalls = $response['tool_calls'] ?? null;
        if (!empty($toolCalls) && is_array($toolCalls)) {
            foreach ($toolCalls as $call) {
                $functionName = $call['function']['name'] ?? '';
                if ($functionName === 'create_payment') {
                    $rawArgs = $call['function']['arguments'] ?? '{}';
                    $args = is_array($rawArgs) ? $rawArgs : (json_decode($rawArgs, true) ?: []);

                    // Гарантируем точную фиксированную сумму тарифа в формате ЮKassa
                    $args['amount'] = [
                        'value'    => number_format((float)$price, 2, '.', ''),
                        'currency' => 'RUB',
                    ];
                    if (empty($args['description'])) {
                        $args['description'] = "Закреп объявления #{$adId} на {$hours} ч";
                    }
                    $args['metadata'] = [
                        'ad_id'    => $adId,
                        'hours'    => $hours,
                        'pay_type' => 'pin',
                    ];
                    // Метод оплаты: ограничиваем только СБП только при YOOKASSA_FORCE_SBP === true в боевом режиме
                    if ($forceSbp) {
                        $args['payment_method_data'] = [
                            'type' => 'sbp',
                        ];
                    } else {
                        unset($args['payment_method_data']);
                    }

                    // Фиксация решения LLM (Шаг 2 трассировки)
                    try {
                        $tracer->logAgentDecision(
                            $adId,
                            $pinModel,
                            count($photosTypes),
                            $photosTypes,
                            $llmDuration,
                            true,
                            'create_payment',
                            $args,
                            null,
                            $toolCalls,
                            $traceId
                        );
                    } catch (\Throwable $e) {}

                    $paymentId = null;
                    $confirmUrl = null;
                    $creationError = null;
                    $mcpHttpCode = 200;
                    $mcpDuration = 0;

                    $transport = defined('PIN_PAYMENT_TRANSPORT') ? (string)PIN_PAYMENT_TRANSPORT : 'mcp';
                    $usedTransport = $transport;

                    // Логика создания платежа с честным приоритетом ЮKassa MCP ('mcp' по умолчанию)
                    if ($transport === 'rest_sbp') {
                        // Опциональный режим: сначала прямой шлюз YooKassaClient (СБП)
                        $restResult = $this->tryCreateViaRestSbp($adId, $price, $args['description'], $hours);
                        $paymentId = $restResult['payment_id'];
                        $confirmUrl = $restResult['confirmation_url'];
                        $creationError = $restResult['error'];
                        $mcpDuration = $restResult['duration_ms'];

                        if (empty($paymentId) || empty($confirmUrl)) {
                            $usedTransport = 'mcp_fallback';
                            try {
                                $tracer->logRpcRequest($adId, 'create_payment', $args, $mcpEndpoint, $traceId);
                            } catch (\Throwable $e) {}
                            $mcpResult = $mcpClient->callTool('create_payment', $args);
                            $stats = method_exists($mcpClient, 'getLastRequestStats') ? $mcpClient->getLastRequestStats() : [];
                            $mcpHttpCode = (int)($stats['http_code'] ?? 200);
                            $mcpDuration = (int)($stats['duration_ms'] ?? 0);
                            if ($mcpResult['success'] && !empty($mcpResult['data'])) {
                                $data = $mcpResult['data'];
                                $paymentId = $data['id'] ?? $data['payment_id'] ?? null;
                                $confirmUrl = $data['confirmation_url'] ?? $data['confirmation']['confirmation_url'] ?? null;
                            } else {
                                $creationError = $mcpResult['error'] ?? $creationError;
                            }
                            try {
                                $tracer->logRpcResponse($adId, $mcpHttpCode, $mcpDuration, !empty($paymentId) && !empty($confirmUrl), $paymentId, $confirmUrl, $creationError, $traceId);
                            } catch (\Throwable $e) {}
                        }
                    } else {
                        // Основной транспорт по умолчанию: нативный вызов ЮKassa MCP tools/call
                        try {
                            $tracer->logRpcRequest($adId, 'create_payment', $args, $mcpEndpoint, $traceId);
                        } catch (\Throwable $e) {}

                        $mcpResult = $mcpClient->callTool('create_payment', $args);
                        $stats = method_exists($mcpClient, 'getLastRequestStats') ? $mcpClient->getLastRequestStats() : [];
                        $mcpHttpCode = (int)($stats['http_code'] ?? 200);
                        $mcpDuration = (int)($stats['duration_ms'] ?? 0);

                        if ($mcpResult['success'] && !empty($mcpResult['data'])) {
                            $data = $mcpResult['data'];
                            $paymentId = $data['id'] ?? $data['payment_id'] ?? null;
                            $confirmUrl = $data['confirmation_url'] ?? $data['confirmation']['confirmation_url'] ?? null;
                        } else {
                            $creationError = $mcpResult['error'] ?? 'MCP create_payment error';
                        }

                        try {
                            $tracer->logRpcResponse(
                                $adId,
                                $mcpHttpCode,
                                $mcpDuration,
                                !empty($paymentId) && !empty($confirmUrl),
                                $paymentId ? (string)$paymentId : null,
                                $confirmUrl ? (string)$confirmUrl : null,
                                $creationError,
                                $traceId
                            );
                        } catch (\Throwable $e) {}

                        // Аварийный fallback на REST API YooKassaClient, только если MCP не сработал и REST настроен
                        if (empty($paymentId) || empty($confirmUrl)) {
                            $restResult = $this->tryCreateViaRestSbp($adId, $price, $args['description'], $hours);
                            if (!empty($restResult['payment_id']) && !empty($restResult['confirmation_url'])) {
                                $usedTransport = 'rest_sbp_fallback';
                                $paymentId = $restResult['payment_id'];
                                $confirmUrl = $restResult['confirmation_url'];
                                $mcpDuration = $restResult['duration_ms'];
                                $creationError = null;
                            } elseif (!empty($restResult['error'])) {
                                $creationError = $restResult['error'];
                            }
                        }
                    }

                    if ($paymentId && $confirmUrl) {
                        return [
                            'approved'         => true,
                            'payment_id'       => (string)$paymentId,
                            'confirmation_url' => (string)$confirmUrl,
                            'reason'           => 'Модерация пройдена успешно. Счет в ЮKassa выставлен.',
                            'raw_response'     => $response,
                            'trace_summary'    => array_merge($baseSummary, [
                                'llm_duration'   => $llmDuration,
                                'approved'       => true,
                                'refusal_reason' => null,
                                'tool_call_name' => 'create_payment',
                                'tool_call_args' => $args,
                                'mcp_http_code'  => $mcpHttpCode,
                                'mcp_duration'   => $mcpDuration,
                                'payment_id'     => (string)$paymentId,
                                'confirm_url'    => (string)$confirmUrl,
                                'transport'      => $usedTransport,
                            ]),
                        ];
                    }

                    // Если создание платежа завершилось ошибкой
                    $failReason = 'Ошибка создания счета в ЮKassa: ' . ($creationError ?: 'не удалось получить ссылку на оплату');
                    return [
                        'approved'         => false,
                        'payment_id'       => null,
                        'confirmation_url' => null,
                        'reason'           => $failReason,
                        'raw_response'     => $response,
                        'trace_summary'    => array_merge($baseSummary, [
                            'llm_duration'   => $llmDuration,
                            'approved'       => false,
                            'refusal_reason' => $failReason,
                            'tool_call_name' => 'create_payment',
                            'tool_call_args' => $args,
                            'mcp_http_code'  => $mcpHttpCode,
                            'mcp_duration'   => $mcpDuration,
                            'payment_id'     => null,
                            'confirm_url'    => null,
                            'transport'      => $usedTransport,
                        ]),
                    ];
                }
            }
        }

        // Если tool_calls отсутствует — модель вернула мотивированный отказ
        $refusal = trim((string)($response['content'] ?? ''));
        if ($refusal === '') {
            $refusal = 'Объявление не соответствует правилам безопасности сервиса.';
        }

        try {
            $tracer->logAgentDecision(
                $adId,
                $pinModel,
                count($photosTypes),
                $photosTypes,
                $llmDuration,
                false,
                null,
                null,
                $refusal,
                null,
                $traceId
            );
        } catch (\Throwable $e) {}

        return [
            'approved'         => false,
            'payment_id'       => null,
            'confirmation_url' => null,
            'reason'           => $refusal,
            'raw_response'     => $response,
            'trace_summary'    => array_merge($baseSummary, [
                'llm_duration'   => $llmDuration,
                'approved'       => false,
                'refusal_reason' => $refusal,
                'tool_call_name' => null,
                'tool_call_args' => null,
                'mcp_duration'   => 0,
                'payment_id'     => null,
                'confirm_url'    => null,
            ]),
        ];
    }

    /**
     * Вспомогательное создание платежа через прямой REST-шлюз ЮKassa (СБП)
     */
    private function tryCreateViaRestSbp(int $adId, float $price, string $description, int $hours): array {
        require_once __DIR__ . '/YooKassaClient.php';
        $yooClient = new YooKassaClient();
        if (!$yooClient->isConfigured()) {
            return ['payment_id' => null, 'confirmation_url' => null, 'error' => null, 'duration_ms' => 0];
        }

        $authorChatId = '';
        if (class_exists('Db')) {
            try {
                $dbInstance = Db::getInstance();
                if ($dbInstance->isConnected()) {
                    $adRow = $dbInstance->getAdInfo($adId);
                    $authorChatId = (string)($adRow['chat_id'] ?? '');
                }
            } catch (\Throwable $e) {}
        }

        $forceSbp = (!defined('YOOKASSA_TEST_MODE') || YOOKASSA_TEST_MODE !== true)
            && defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true;
        $startTs = microtime(true);
        $sbpRes = $yooClient->createPayment(
            $adId,
            $authorChatId,
            $price,
            $description,
            null,
            null,
            ['pay_type' => 'pin', 'hours' => (string)$hours],
            $forceSbp
        );
        $durationMs = (int)round((microtime(true) - $startTs) * 1000);

        if ($sbpRes && !empty($sbpRes['payment_id']) && !empty($sbpRes['confirmation_url'])) {
            return [
                'payment_id'       => (string)$sbpRes['payment_id'],
                'confirmation_url' => (string)$sbpRes['confirmation_url'],
                'error'            => null,
                'duration_ms'      => $durationMs,
            ];
        }

        return [
            'payment_id'       => null,
            'confirmation_url' => null,
            'error'            => $yooClient->getLastError(),
            'duration_ms'      => $durationMs,
        ];
    }

    /**
     * Быстрая проверка доступности прямого URL изображения (cURL HEAD или get_headers, 2 сек)
     */
    private function checkUrlAccessible(string $url): bool {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        if (!function_exists('curl_init')) {
            $context = stream_context_create([
                'http' => ['method' => 'HEAD', 'timeout' => 2, 'ignore_errors' => true],
                'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $headers = @get_headers($url, false, $context);
            if (!empty($headers) && is_array($headers)) {
                return (bool)preg_match('/HTTP\/\S+\s+200/', $headers[0] ?? '');
            }
            return false;
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 2);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);

        curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return $httpCode === 200;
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
