<?php
/**
 * tests/test_rules_admin_link.php
 *
 * Автоматический тест для Задачи 19:
 * 1. Формирование диплинка администратора (getMaxAdminDeepLink)
 * 2. Канонический текст сообщения правил с HTML-ссылкой (getRulesMessageText)
 * 3. Клавиатура раздела «Правила» (getMaxRulesKeyboard)
 * 4. Регулярные выражения обработки диплинка (/start admin, /start_admin, /start?start=admin)
 * 5. Отправка нативного контакта администратора без номера телефона (sendAdminContact)
 * 6. Проверка синтаксиса файлов проекта (php -l)
 */

// Определяем константы до подключения файлов для имитации настроенного боевого режима
if (!defined('MAX_ADMIN_USER_ID')) {
    define('MAX_ADMIN_USER_ID', 777000111);
}
if (!defined('MAX_BOT_NAME')) {
    define('MAX_BOT_NAME', '@baraholka_test_bot');
}

require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';

$errors = [];

echo "====================================================\n";
echo " Запуск тестов для Задачи 19: Ссылка и контакт админа\n";
echo "====================================================\n\n";

// -----------------------------------------------------------------------------
// 1. Проверка формирования диплинка getMaxAdminDeepLink()
// -----------------------------------------------------------------------------
echo "[ТЕСТ 1] Проверка формирования диплинка getMaxAdminDeepLink()\n";
$deepLink = getMaxAdminDeepLink();
$expectedLink = "https://max.ru/baraholka_test_bot?start=admin";

if ($deepLink === $expectedLink) {
    echo "  PASS: Диплинк сформирован корректно: {$deepLink}\n";
} else {
    $errors[] = "FAIL: Ожидался диплинк '{$expectedLink}', получено: '{$deepLink}'";
}

// Проверка fallback при отсутствии ID админа (через отдельный subprocess)
$cmdNoAdmin = 'php -r "define(\'MAX_ADMIN_USER_ID\', 0); define(\'MAX_BOT_NAME\', \'bot\'); require \'' . addslashes(__DIR__ . '/../func.lib.php') . '\'; echo getMaxAdminDeepLink();"';
$deepLinkZero = shell_exec($cmdNoAdmin);
if (trim((string)$deepLinkZero) === '#') {
    echo "  PASS: При MAX_ADMIN_USER_ID=0 диплинк возвращает '#'\n";
} else {
    $errors[] = "FAIL: При MAX_ADMIN_USER_ID=0 ожидался '#', получено: '{$deepLinkZero}'";
}

// -----------------------------------------------------------------------------
// 2. Проверка текста правил getRulesMessageText()
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 2] Проверка текста правил getRulesMessageText()\n";
$rulesWithLink = getRulesMessageText($deepLink);

if (str_contains($rulesWithLink, '<a href="https://max.ru/baraholka_test_bot?start=admin">Написать админу</a>')) {
    echo "  PASS: Текст правил содержит кликабельную HTML-ссылку на админа\n";
} else {
    $errors[] = "FAIL: Текст правил не содержит ожидаемую HTML-ссылку: {$rulesWithLink}";
}

if (str_contains($rulesWithLink, '📜 <b>Правила барахолки:</b>') && str_contains($rulesWithLink, '💬 Связь с администрацией:')) {
    echo "  PASS: Текст правил содержит корректные заголовки и разделы\n";
} else {
    $errors[] = "FAIL: В тексте правил отсутствуют необходимые разделы";
}

// Проверка fallback в тексте правил без ссылки или с '#'
$rulesFallback = getRulesMessageText('#');
if (str_contains($rulesFallback, '💬 Связь с администрацией: Написать админу') && !str_contains($rulesFallback, '<a href')) {
    echo "  PASS: При отсутствии валидной ссылки тег <a> не генерируется (fallback)\n";
} else {
    $errors[] = "FAIL: Некорректный fallback при adminLink='#': {$rulesFallback}";
}

// -----------------------------------------------------------------------------
// 3. Проверка клавиатуры раздела «Правила» (getMaxRulesKeyboard)
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 3] Проверка клавиатуры раздела «Правила» getMaxRulesKeyboard()\n";
$rulesKb = getMaxRulesKeyboard();

if (!is_array($rulesKb) || count($rulesKb) !== 2) {
    $errors[] = "FAIL: Клавиатура правил должна содержать ровно 2 строки кнопок";
} else {
    $btnAdmin = $rulesKb[0][0] ?? [];
    $btnBack = $rulesKb[1][0] ?? [];

    if (($btnAdmin['type'] ?? '') === 'callback'
        && ($btnAdmin['payload'] ?? '') === 'btn_contact_admin'
        && str_contains($btnAdmin['text'] ?? '', 'Написать админу')
    ) {
        echo "  PASS: Кнопка '✍️ Написать админу' (payload: btn_contact_admin) присутствует\n";
    } else {
        $errors[] = "FAIL: Некорректная кнопка админа: " . json_encode($btnAdmin, JSON_UNESCAPED_UNICODE);
    }

    if (($btnBack['type'] ?? '') === 'callback'
        && ($btnBack['payload'] ?? '') === 'btn_cancel'
    ) {
        echo "  PASS: Кнопка '🔙 В главное меню' (payload: btn_cancel) присутствует\n";
    } else {
        $errors[] = "FAIL: Некорректная кнопка назад: " . json_encode($btnBack, JSON_UNESCAPED_UNICODE);
    }
}

// -----------------------------------------------------------------------------
// 4. Проверка регулярного выражения диплинка (/start admin, /start_admin, /start?start=admin)
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 4] Проверка регулярного выражения обработки диплинка\n";
$pattern = '/^\/start(?:[\s_]+|\?start=)admin\b/i';

$testCases = [
    '/start admin'        => true,
    '/start  admin'       => true,
    '/start_admin'        => true,
    '/start?start=admin'  => true,
    '/START ADMIN'        => true,
    '/start admin '       => true,
    '/start'              => false,
    '/start author_123'   => false,
    '/start administrator'=> false,
    'привет'              => false,
];

foreach ($testCases as $input => $shouldMatch) {
    $isMatch = (bool)preg_match($pattern, $input);
    if ($isMatch === $shouldMatch) {
        echo "  PASS: Вход '{$input}' => " . ($isMatch ? 'MATCH' : 'NO MATCH') . " (ожидалось)\n";
    } else {
        $errors[] = "FAIL: Вход '{$input}': ожидалось " . ($shouldMatch ? 'MATCH' : 'NO MATCH') . ", получено " . ($isMatch ? 'MATCH' : 'NO MATCH');
    }
}

// -----------------------------------------------------------------------------
// 5. Проверка логики sendAdminContact() через Mock-клиент
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 5] Проверка sendAdminContact() через Mock-клиент\n";

class MockMaxApiClientForContact extends MaxApiClient {
    public array $sentMessages = [];
    public array $sentContacts = [];

    public function __construct() {
        parent::__construct('test_token', 'https://mock.api');
    }

    public function sendMessage(
        int|string $target,
        string $text,
        array $keyboard = [],
        array $attachments = [],
        string $format = 'html',
        bool $notify = true,
        bool $isChat = false
    ): array {
        $this->sentMessages[] = [
            'target'      => (string)$target,
            'text'        => $text,
            'keyboard'    => $keyboard,
            'attachments' => $attachments,
            'format'      => $format,
        ];
        return ['ok' => true];
    }

    public function sendContact(
        int|string $target,
        string $text,
        int|string $contactId,
        string $contactName = 'Продавец',
        array $keyboard = []
    ): array {
        $this->sentContacts[] = [
            'target'      => (string)$target,
            'text'        => $text,
            'contactId'   => (string)$contactId,
            'contactName' => $contactName,
            'keyboard'    => $keyboard,
        ];
        return parent::sendContact($target, $text, $contactId, $contactName, $keyboard);
    }
}

$mockClient = new MockMaxApiClientForContact();

// 5.1. Случай: Пользователь является администратором (userId === MAX_ADMIN_USER_ID)
$adminUserId = MAX_ADMIN_USER_ID;
sendAdminContact($mockClient, $adminUserId);

if (count($mockClient->sentContacts) === 0 && count($mockClient->sentMessages) === 1) {
    $msg = $mockClient->sentMessages[0];
    if (str_contains($msg['text'], 'Вы являетесь администратором бота')) {
        echo "  PASS: Для администратора отправлена подсказка, карточка контакта не создается\n";
    } else {
        $errors[] = "FAIL: Неверный текст подсказки для администратора: {$msg['text']}";
    }
} else {
    $errors[] = "FAIL: Для администратора не должно вызываться sendContact";
}

// Очищаем mock-хранилище
$mockClient->sentMessages = [];
$mockClient->sentContacts = [];

// 5.2. Случай: Обычный пользователь запрашивает контакт администратора
$regularUserId = 123456789;
sendAdminContact($mockClient, $regularUserId);

if (count($mockClient->sentContacts) === 1) {
    $contactCall = $mockClient->sentContacts[0];
    if ($contactCall['target'] === (string)$regularUserId
        && $contactCall['contactId'] === (string)MAX_ADMIN_USER_ID
        && $contactCall['contactName'] === 'Администратор барахолки'
    ) {
        echo "  PASS: sendContact вызван с правильным target, contactId и contactName\n";
    } else {
        $errors[] = "FAIL: Неверные параметры sendContact: " . json_encode($contactCall, JSON_UNESCAPED_UNICODE);
    }
} else {
    $errors[] = "FAIL: sendContact не был вызван для обычного пользователя";
}

// Проверяем сгенерированное вложение в sendMessage
if (count($mockClient->sentMessages) === 1) {
    $sentMsg = $mockClient->sentMessages[0];
    $att = $sentMsg['attachments'][0] ?? [];
    $attType = $att['type'] ?? '';
    $attPayload = $att['payload'] ?? [];

    if ($attType === 'contact'
        && ($attPayload['contact_id'] ?? '') === (string)MAX_ADMIN_USER_ID
        && ($attPayload['name'] ?? '') === 'Администратор барахолки'
    ) {
        echo "  PASS: Вложение типа 'contact' содержит только name и contact_id (Privacy by Design)\n";
    } else {
        $errors[] = "FAIL: Некорректная структура attachment contact: " . json_encode($att, JSON_UNESCAPED_UNICODE);
    }

    // Проверяем отсутствие номера телефона в тексте и во вложении
    $allJson = json_encode($sentMsg, JSON_UNESCAPED_UNICODE);
    if (!str_contains($allJson, 'phone') && !preg_match('/\+?[78]\d{10}/', $allJson)) {
        echo "  PASS: Номер телефона администратора полностью скрыт и отсутствует в сообщении\n";
    } else {
        $errors[] = "FAIL: В исходящем сообщении обнаружены признаки номера телефона!";
    }
} else {
    $errors[] = "FAIL: Сообщение с контактом не было отправлено";
}

// 5.3. Случай: MAX_ADMIN_USER_ID = 0 (через subprocess)
$subCode = 'define("MAX_ADMIN_USER_ID", 0); '
    . 'require ' . var_export(__DIR__ . '/../classes/MaxApiClient.php', true) . '; '
    . 'require ' . var_export(__DIR__ . '/../keyboard.php', true) . '; '
    . 'require ' . var_export(__DIR__ . '/../func.lib.php', true) . '; '
    . 'class MockZeroCli extends MaxApiClient { '
    . '    public function __construct() { parent::__construct("t", "https://m"); } '
    . '    public function sendMessage(int|string $t, string $msg, array $kb = [], array $att = [], string $f = "html", bool $n = true, bool $c = false): array { '
    . '        echo $msg; '
    . '        return ["ok" => true]; '
    . '    } '
    . '} '
    . '$c = new MockZeroCli(); '
    . 'sendAdminContact($c, 12345);';

$b64 = base64_encode($subCode);
$zeroAdminOutput = shell_exec('php -r "eval(base64_decode(\'' . $b64 . '\'));"');
if (str_contains((string)$zeroAdminOutput, 'Контакт администратора временно недоступен')) {
    echo "  PASS: При MAX_ADMIN_USER_ID=0 бот сообщает о временной недоступности контакта\n";
} else {
    $errors[] = "FAIL: При MAX_ADMIN_USER_ID=0 ожидалось уведомление о недоступности, получено: {$zeroAdminOutput}";
}

// -----------------------------------------------------------------------------
// 6. Проверка синтаксиса файлов проекта (php -l)
// -----------------------------------------------------------------------------
echo "\n[ТЕСТ 6] Проверка синтаксиса файлов проекта (php -l)\n";
$filesToCheck = [
    __DIR__ . '/../keyboard.php',
    __DIR__ . '/../func.lib.php',
    __DIR__ . '/../bot_handler.php',
    file_exists(__DIR__ . '/../config.php') ? __DIR__ . '/../config.php' : __DIR__ . '/../config.sample.php',
];

foreach ($filesToCheck as $file) {
    $output = [];
    $returnCode = 0;
    exec("php -l " . escapeshellarg($file), $output, $returnCode);
    $relName = basename($file);
    if ($returnCode === 0) {
        echo "  PASS: Синтаксис {$relName} корректен\n";
    } else {
        $errors[] = "FAIL: Ошибка синтаксиса в {$relName}: " . implode("\n", $output);
    }
}

// -----------------------------------------------------------------------------
// Итоги тестирования
// -----------------------------------------------------------------------------
echo "\n====================================================\n";
if (empty($errors)) {
    echo " ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО! (Ошибок: 0)\n";
    echo "====================================================\n";
    exit(0);
} else {
    echo " ОБНАРУЖЕНЫ ОШИБКИ (" . count($errors) . "):\n";
    foreach ($errors as $err) {
        echo " - {$err}\n";
    }
    echo "====================================================\n";
    exit(1);
}
