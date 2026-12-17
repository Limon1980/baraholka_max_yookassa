<?php
/**
 * tests/test_channel_referral_prompt.php
 *
 * Автономный тест для Задачи 32: Реферальное сообщение после первой публикации за день.
 * Работает без реального config.php, без локальной БД и без HTTP-запросов.
 */

require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';

$errors = [];

function assertTrue(bool $condition, string $message, array &$errors): void {
    if ($condition) {
        echo "  PASS: {$message}\n";
    } else {
        echo "  FAIL: {$message}\n";
        $errors[] = $message;
    }
}

class MockMaxApiClient extends MaxApiClient {
    /** @var array<int, array{method: string, endpoint: string, query: array, body: ?array}> */
    public array $capturedRequests = [];

    public function __construct() {
        parent::__construct('mock_token', 'https://mock.max.local');
    }

    public function request(
        string $httpMethod,
        string $endpoint,
        array $queryParams = [],
        ?array $body = null,
        array $headers = []
    ): array {
        $this->capturedRequests[] = [
            'method'   => $httpMethod,
            'endpoint' => $endpoint,
            'query'    => $queryParams,
            'body'     => $body,
        ];
        return [
            'ok'    => true,
            'code'  => 200,
            'data'  => ['message' => ['body' => ['mid' => 'mock_mid_' . count($this->capturedRequests)]]],
            'error' => null,
        ];
    }
}

class MockDb extends Db {
    public bool $shouldSendReferral = true;

    protected function connect(): void {
        // Не подключаемся к реальной БД в unit-тесте
    }

    public function shouldSendDailyReferralPrompt(string|int $chatId): bool {
        return $this->shouldSendReferral;
    }
}

echo "====================================================\n";
echo " Тест Задачи 32: Реферальное сообщение после публикации\n";
echo "====================================================\n\n";

// -----------------------------------------------------------------------------
// 1. Проверка getMaxChannelShareUrl()
// -----------------------------------------------------------------------------
echo "[ТЕСТ 1] Проверка getMaxChannelShareUrl()\n";
$shareUrl = getMaxChannelShareUrl();
assertTrue(
    str_starts_with($shareUrl, 'https://max.ru/') && strlen($shareUrl) > strlen('https://max.ru/'),
    "getMaxChannelShareUrl() возвращает валидный URL вида https://max.ru/... ({$shareUrl})",
    $errors
);

$funcLibPath = __DIR__ . '/../func.lib.php';
$cmdPlaceholder = 'php -r "define(\'MAX_CHANNEL_NAME\', \'your_channel_name\'); require \'' . addslashes($funcLibPath) . '\'; echo getMaxChannelShareUrl();"';
$outPlaceholder = trim((string)shell_exec($cmdPlaceholder));
assertTrue(
    $outPlaceholder === 'https://max.ru/channel_anapa_baraholka',
    'При MAX_CHANNEL_NAME === "your_channel_name" возвращается fallback https://max.ru/channel_anapa_baraholka',
    $errors
);

$cmdEmpty = 'php -r "require \'' . addslashes($funcLibPath) . '\'; echo getMaxChannelShareUrl();"';
$outEmpty = trim((string)shell_exec($cmdEmpty));
assertTrue(
    $outEmpty === 'https://max.ru/channel_anapa_baraholka',
    'Если MAX_CHANNEL_NAME не задана, возвращается fallback https://max.ru/channel_anapa_baraholka',
    $errors
);

// -----------------------------------------------------------------------------
// 2. Проверка getChannelReferralPromptText()
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 2] Проверка getChannelReferralPromptText()\n";
$promptText = getChannelReferralPromptText();
assertTrue(
    $promptText !== '' && !str_contains($promptText, 'http://') && !str_contains($promptText, 'https://') && !str_contains($promptText, 'max.ru'),
    'Первое сообщение (просьба) не содержит http://, https:// и max.ru',
    $errors
);

// -----------------------------------------------------------------------------
// 3. Проверка getChannelReferralShareText()
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 3] Проверка getChannelReferralShareText()\n";
$shareText = getChannelReferralShareText();
assertTrue(
    str_contains(mb_strtolower($shareText), 'бесплатн')
        && str_contains(mb_strtolower($shareText), 'через бота')
        && str_contains($shareText, 'без VPN'),
    'Второе сообщение содержит преимущества (бесплатное размещение, подача через бота, без VPN)',
    $errors
);
assertTrue(
    $shareText === strip_tags($shareText),
    'Второе сообщение не содержит HTML-тегов (чистый текст для пересылки)',
    $errors
);
assertTrue(
    str_contains($shareText, 'https://max.ru/'),
    'Второе сообщение содержит ссылку https://max.ru/...',
    $errors
);

// -----------------------------------------------------------------------------
// 4. Первое объявление за день (shouldSendDailyReferralPrompt === true)
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 4] Первое объявление за день -> 3 сообщения\n";
$mockClient1 = new MockMaxApiClient();
$mockDb1 = new MockDb();
$mockDb1->shouldSendReferral = true;

$successMsg = "🎉 <b>Ваше объявление #101 успешно опубликовано!</b>";
notifyAuthorAdPublished($mockClient1, $mockDb1, '123456', $successMsg);

assertTrue(
    count($mockClient1->capturedRequests) === 3,
    'Отправлено ровно 3 сообщения (получено: ' . count($mockClient1->capturedRequests) . ')',
    $errors
);

if (count($mockClient1->capturedRequests) === 3) {
    $req1 = $mockClient1->capturedRequests[0];
    $req2 = $mockClient1->capturedRequests[1];
    $req3 = $mockClient1->capturedRequests[2];

    assertTrue(
        ($req1['body']['text'] ?? '') === $successMsg && empty($req1['body']['attachments']),
        '1-е сообщение: уведомление об успехе без клавиатуры',
        $errors
    );
    assertTrue(
        ($req2['body']['text'] ?? '') === $promptText
            && !str_contains((string)($req2['body']['text'] ?? ''), 'https://')
            && empty($req2['body']['attachments']),
        '2-е сообщение: текст просьбы без URL и без клавиатуры',
        $errors
    );

    $req3Attachments = $req3['body']['attachments'] ?? [];
    $hasInlineKeyboard = false;
    foreach ($req3Attachments as $att) {
        if (($att['type'] ?? '') === 'inline_keyboard' && !empty($att['payload']['buttons'])) {
            $hasInlineKeyboard = true;
            break;
        }
    }
    assertTrue(
        ($req3['body']['text'] ?? '') === $shareText
            && $hasInlineKeyboard
            && !empty($req3['body']['format'])
            && $req3['body']['format'] === 'html',
        '3-е сообщение: визитка со ссылкой, с клавиатурой getMaxStartKeyboard() и format = "html"',
        $errors
    );
}

// -----------------------------------------------------------------------------
// 5. Второе объявление за день (shouldSendDailyReferralPrompt === false)
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 5] Второе объявление за день -> 1 сообщение\n";
$mockClient2 = new MockMaxApiClient();
$mockDb2 = new MockDb();
$mockDb2->shouldSendReferral = false;

notifyAuthorAdPublished($mockClient2, $mockDb2, '123456', $successMsg);

assertTrue(
    count($mockClient2->capturedRequests) === 1,
    'Отправлено ровно 1 сообщение (получено: ' . count($mockClient2->capturedRequests) . ')',
    $errors
);

if (count($mockClient2->capturedRequests) === 1) {
    $onlyReq = $mockClient2->capturedRequests[0];
    $hasKeyboard = false;
    foreach (($onlyReq['body']['attachments'] ?? []) as $att) {
        if (($att['type'] ?? '') === 'inline_keyboard' && !empty($att['payload']['buttons'])) {
            $hasKeyboard = true;
            break;
        }
    }
    assertTrue(
        ($onlyReq['body']['text'] ?? '') === $successMsg && $hasKeyboard,
        'Единственное сообщение содержит уведомление об успехе и клавиатуру getMaxStartKeyboard()',
        $errors
    );
}

// -----------------------------------------------------------------------------
// 6. Защита от пустого format в MaxApiClient::sendMessage() и editMessage()
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 6] Защита от пустого format в MaxApiClient\n";
$mockClient3 = new MockMaxApiClient();
$mockClient3->sendMessage('123456', 'Plain text message', [], [], '');
$mockClient3->editMessage('mid_1', 'Edited plain text', [], [], '');

assertTrue(
    count($mockClient3->capturedRequests) === 2,
    'Захвачено 2 запроса (sendMessage + editMessage)',
    $errors
);

if (count($mockClient3->capturedRequests) === 2) {
    $sendBody = $mockClient3->capturedRequests[0]['body'] ?? [];
    $editBody = $mockClient3->capturedRequests[1]['body'] ?? [];
    assertTrue(
        !array_key_exists('format', $sendBody),
        'sendMessage() с format="" не добавляет ключ "format" в JSON-тело',
        $errors
    );
    assertTrue(
        !array_key_exists('format', $editBody),
        'editMessage() с format="" не добавляет ключ "format" в JSON-тело',
        $errors
    );
}

// -----------------------------------------------------------------------------
// Итог
// -----------------------------------------------------------------------------
echo "\n====================================================\n";
if (empty($errors)) {
    echo "ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "ОБНАРУЖЕНЫ ОШИБКИ (" . count($errors) . "):\n";
    foreach ($errors as $err) {
        echo " - {$err}\n";
    }
    exit(1);
}
