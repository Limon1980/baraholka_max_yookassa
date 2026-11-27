<?php
/**
 * scripts/test_mcp_debug.php — Консольная утилита углубленной диагностики ЮKassa MCP и OpenRouter Vision
 * 
 * Запуск на сервере: php scripts/test_mcp_debug.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/YooKassaMcpClient.php';
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../classes/AiModerator.php';
require_once __DIR__ . '/../classes/Db.php';

echo "====================================================================\n";
echo "  ДИАГНОСТИКА ЮKASSA MCP И OPENROUTER VISION (ЗАДАЧА 21)\n";
echo "====================================================================\n\n";

// 1. Проверка конфигурации
echo "[1] ПРОВЕРКА КОНФИГУРАЦИИ (config.php):\n";
$mcpUrl = defined('YOOKASSA_MCP_URL') ? YOOKASSA_MCP_URL : 'не задан';
$mcpToken = defined('YOOKASSA_MCP_TOKEN') ? YOOKASSA_MCP_TOKEN : '';
$openRouterKey = defined('OPENROUTER_API_KEY') ? OPENROUTER_API_KEY : '';
$pinModel = defined('OPENROUTER_PIN_MODEL') ? OPENROUTER_PIN_MODEL : 'не задана';
$pinEnabled = defined('PIN_SLOT_ENABLED') ? PIN_SLOT_ENABLED : false;

echo "  • YOOKASSA_MCP_URL:       {$mcpUrl}\n";
echo "  • YOOKASSA_MCP_TOKEN:     ";
if (empty($mcpToken) || $mcpToken === 'YOUR_YOOKASSA_MCP_TOKEN') {
    echo "⚠️ НЕ ЗАДАН (стоит значение по умолчанию: '$mcpToken')\n";
    echo "    👉 Выпустите токен в ЛК ЮKassa (Интеграция → Доступы к магазину → Токены для MCP) и укажите в config.php\n";
} else {
    $masked = substr($mcpToken, 0, 8) . '...' . substr($mcpToken, -4);
    $len = strlen($mcpToken);
    $hasWhitespace = preg_match('/\s/', $mcpToken);
    echo "Задан ({$len} символов, {$masked})" . ($hasWhitespace ? " ⚠️ ВНИМАНИЕ: содержит пробелы/переносы строк!" : " [OK]") . "\n";
}

echo "  • OPENROUTER_API_KEY:     " . (empty($openRouterKey) ? "❌ НЕ ЗАДАН" : "Задан (" . substr($openRouterKey, 0, 8) . "...)") . "\n";
echo "  • OPENROUTER_PIN_MODEL:   {$pinModel}\n";
echo "  • PIN_SLOT_ENABLED:       " . ($pinEnabled ? "✅ Включено (true)" : "❌ Выключено (false)") . "\n\n";

// 2. Прямой сетевой запрос к MCP серверу через cURL
echo "[2] ПРОВЕРКА СЕТЕВОГО ПОДКЛЮЧЕНИЯ К YOOKASSA MCP:\n";
$targetUrl = rtrim($mcpUrl, '/');

$ch = curl_init($targetUrl);
$payload = json_encode([
    'jsonrpc' => '2.0',
    'id'      => 1,
    'method'  => 'tools/list',
    'params'  => new stdClass(),
], JSON_UNESCAPED_UNICODE);

$headers = [
    'Content-Type: application/json',
    'Accept: application/json, text/event-stream',
];
if (!empty($mcpToken) && $mcpToken !== 'YOUR_YOOKASSA_MCP_TOKEN') {
    $headers[] = 'Authorization: Bearer ' . trim($mcpToken);
}

curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
curl_setopt($ch, CURLOPT_ENCODING, ''); // Авто-распаковка gzip/deflate/br
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
curl_setopt($ch, CURLOPT_HEADER, true);

$fullResponse = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$curlErr = curl_error($ch);
$curlErrno = curl_errno($ch);
curl_close($ch);

if ($fullResponse === false || $curlErrno !== 0) {
    echo "  ❌ Ошибка cURL ({$curlErrno}): {$curlErr}\n";
} else {
    $respHeaders = substr($fullResponse, 0, $headerSize);
    $respBody = substr($fullResponse, $headerSize);
    echo "  • HTTP Статус: {$httpCode}\n";
    echo "  • Заголовки ответа:\n";
    foreach (explode("\r\n", trim($respHeaders)) as $hLine) {
        if (!empty($hLine)) {
            echo "      " . $hLine . "\n";
        }
    }
    echo "  • Тело ответа (первые 500 байт):\n";
    echo "      " . (trim($respBody) === '' ? '(пустое тело)' : substr($respBody, 0, 500)) . "\n";

    $decoded = json_decode($respBody, true);
    if (is_array($decoded)) {
        echo "  ✅ Тело является валидным JSON!\n";
        if (isset($decoded['result']['tools'])) {
            echo "  🎉 УСПЕХ: Найдено инструментов: " . count($decoded['result']['tools']) . "\n";
            foreach ($decoded['result']['tools'] as $t) {
                echo "      - " . ($t['name'] ?? 'unknown') . ": " . ($t['description'] ?? '') . "\n";
            }
        } elseif (isset($decoded['error']) || isset($decoded['description'])) {
            $errDesc = $decoded['description'] ?? ($decoded['error']['message'] ?? json_encode($decoded['error']));
            echo "  ℹ️ Сервер вернул диагностику: {$errDesc}\n";
        }
    } else {
        echo "  ❌ Тело ответа НЕ является JSON! (json_last_error: " . json_last_error_msg() . ")\n";
    }
}

echo "\n[3] ТЕСТИРОВАНИЕ ВЫЗОВА ИНСТРУМЕНТА create_payment В MCP:\n";
// Сбрасываем старый кэш для получения актуальной схемы от сервера ЮKassa
$cacheFile = __DIR__ . '/../cache/yookassa_mcp_tools.json';
if (file_exists($cacheFile)) {
    @unlink($cacheFile);
    echo "  ℹ️ Старый кэш схем инструментов очищен.\n";
}
$mcpClient = new YooKassaMcpClient();

echo "  • Попытка создать тестовый платеж на 100 ₽ через ЮKassa MCP...\n";
$res = $mcpClient->createPayment(100.00, 'Тестовый закреп (диагностика)', ['test' => 1]);
if ($res !== null) {
    echo "  ✅ ПЛАТЕЖ УСПЕШНО СОЗДАН!\n";
    echo "      Payment ID: {$res['payment_id']}\n";
    echo "      Ссылка на оплату: {$res['confirmation_url']}\n";
} else {
    echo "  ❌ Не удалось создать платеж через MCP.\n";
    echo "  Проверьте логи в logs/mcp_errors.log или вывод блока [2] выше.\n";
}

echo "\n[4] ПРОВЕРКА OPENROUTER И МОДЕЛИ VISION:\n";
if (empty($openRouterKey)) {
    echo "  ⚠️ OPENROUTER_API_KEY не задан, проверка пропускается.\n";
} else {
    $orClient = new OpenRouterClient($openRouterKey, $pinModel);
    echo "  • Отправка пинг-запроса к модели {$pinModel}...\n";
    $tools = $mcpClient->getOpenRouterTools(['create_payment']);
    echo "  • Передаем целевой MCP инструмент (" . count($tools) . " шт: create_payment) в модель...\n";
    $systemPrompt = "Ты — автономный ИИ-модератор региональной доски объявлений. Если нарушений безопасности нет, ОБЯЗАТЕЛЬНО вызови инструмент create_payment с точной суммой 100.00 RUB и описанием 'Закреп объявления на 6 ч'.";
    $messages = [
        ['role' => 'user', 'content' => 'Объявление: Отдам в добрые руки котенка. Лоток знает, ласковый. +79000000000. Тариф: закреп на 6 часов.'],
    ];
    $orResp = $orClient->chatCompletion($messages, $systemPrompt, 0.1, false, null, $tools);
    if ($orResp['success']) {
        echo "  ✅ OpenRouter ответил успешно!\n";
        if (!empty($orResp['tool_calls'])) {
            echo "  🎉 Модель успешно сформировала tool_calls!\n";
            foreach ($orResp['tool_calls'] as $tc) {
                echo "      Вызов: " . ($tc['function']['name'] ?? '') . " с аргументами: " . ($tc['function']['arguments'] ?? '') . "\n";
            }
        } else {
            echo "  ℹ️ Модель вернула текст без вызова инструментов: " . ($orResp['content'] ?? '') . "\n";
        }
    } else {
        echo "  ❌ Ошибка OpenRouter: " . ($orResp['error'] ?? 'неизвестно') . "\n";
    }
}

echo "\n====================================================================\n";
echo "  ДИАГНОСТИКА ЗАВЕРШЕНА\n";
echo "====================================================================\n";
