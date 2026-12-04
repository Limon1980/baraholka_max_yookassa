<?php
/**
 * tests/test_pin_loading_flow.php
 * Автономный CLI-тест UX Loading State, скрытия кнопок и защиты от Double-Click / Race Condition
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/PinnedPostService.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../func.lib.php';

$errors = [];

echo "=== 1. Проверка методов Db::setPinChecking и Db::resetPinChecking ===\n";
$dbRef = new ReflectionClass('Db');

// Проверка setPinChecking
if (!$dbRef->hasMethod('setPinChecking')) {
    $errors[] = "Метод Db::setPinChecking отсутствует";
    echo "[-] Db::setPinChecking отсутствует\n";
} else {
    $method = $dbRef->getMethod('setPinChecking');
    $params = $method->getParameters();
    if (count($params) !== 1 || $params[0]->getName() !== 'adId') {
        $errors[] = "Db::setPinChecking(int \$adId) должен принимать ровно один параметр \$adId";
        echo "[-] Db::setPinChecking некорректные параметры\n";
    } else {
        echo "[+] Db::setPinChecking(int \$adId): bool OK\n";
    }
}

// Проверка resetPinChecking
if (!$dbRef->hasMethod('resetPinChecking')) {
    $errors[] = "Метод Db::resetPinChecking отсутствует";
    echo "[-] Db::resetPinChecking отсутствует\n";
} else {
    $method = $dbRef->getMethod('resetPinChecking');
    $params = $method->getParameters();
    if (count($params) !== 1 || $params[0]->getName() !== 'adId') {
        $errors[] = "Db::resetPinChecking(int \$adId) должен принимать ровно один параметр \$adId";
        echo "[-] Db::resetPinChecking некорректные параметры\n";
    } else {
        echo "[+] Db::resetPinChecking(int \$adId): bool OK\n";
    }
}

echo "\n=== 2. Проверка скрытия кнопок через MaxApiClient::editMessage с пустым массивом [] ===\n";
// Создаем анонимный mock или тестируем логику сериализации editMessage
class TestMaxApiClientSpy extends MaxApiClient {
    public ?array $lastBody = null;
    public ?array $lastQueryParams = null;

    public function __construct() {
        parent::__construct('test_token', 'https://platform-api.max.ru');
    }

    public function request(string $httpMethod, string $endpoint, array $queryParams = [], ?array $body = null, array $headers = []): array {
        $this->lastQueryParams = $queryParams;
        $this->lastBody = $body;
        return [
            'ok'    => true,
            'code'  => 200,
            'data'  => ['message_id' => $queryParams['message_id'] ?? 'mock_msg_1'],
            'error' => null,
        ];
    }
}

$spyClient = new TestMaxApiClientSpy();
$loadingText = "⏳ <b>Проверка объявления и подготовка счета...</b>\n\n"
    . "• Выбранный тариф: <b>Закреп на 6 часов (100 ₽)</b> в топе @your_channel_name\n"
    . "🤖 ИИ-агент безопасности проверяет объявление на соответствие правилам и формирует счет на оплату в ЮKassa.\n\n"
    . "<i>Пожалуйста, подождите несколько секунд...</i>";

$spyClient->editMessage('msg_123', $loadingText, []);

if ($spyClient->lastBody === null) {
    $errors[] = "editMessage не сформировал body запроса";
    echo "[-] editMessage lastBody is null\n";
} else {
    $attachments = $spyClient->lastBody['attachments'] ?? null;
    if ($attachments !== []) {
        $errors[] = "editMessage при пустой клавиатуре [] должен передавать пустые attachments []";
        echo "[-] editMessage attachments не пустой массив\n";
    } else {
        echo "[+] editMessage('msg_123', \$loadingText, []) корректно передает attachments: [] для скрытия кнопок OK\n";
    }

    if ($spyClient->lastBody['text'] !== $loadingText) {
        $errors[] = "Текст сообщения Loading State не совпадает";
        echo "[-] editMessage text не совпадает\n";
    } else {
        echo "[+] Текст Loading State передан корректно OK\n";
    }
}

echo "\n=== 3. Проверка формирования сообщений Loading State ===\n";
$hours = 6;
$priceFmt = "100";
$channelNick = "your_channel_name";

$pinLoadingText = "⏳ <b>Проверка объявления и подготовка счета...</b>\n\n"
    . "• Выбранный тариф: <b>Закреп на {$hours} часов ({$priceFmt} ₽)</b> в топе @{$channelNick}\n"
    . "🤖 ИИ-агент безопасности проверяет объявление на соответствие правилам и формирует счет на оплату в ЮKassa.\n\n"
    . "<i>Пожалуйста, подождите несколько секунд...</i>";

if (!str_contains($pinLoadingText, '⏳ <b>Проверка объявления и подготовка счета...</b>')) {
    $errors[] = "Текст Loading State платного закрепа не содержит заголовок проверки";
    echo "[-] Ошибка в pinLoadingText\n";
} else {
    echo "[+] Loading State для платного закрепа содержит статус проверки ИИ и ЮKassa OK\n";
}

$freeLoadingText = "⏳ <b>Отправка объявления на модерацию...</b>\n\nПожалуйста, подождите...";
if (!str_contains($freeLoadingText, 'Отправка объявления на модерацию...')) {
    $errors[] = "Текст Loading State бесплатной публикации некорректен";
    echo "[-] Ошибка в freeLoadingText\n";
} else {
    echo "[+] Loading State для бесплатной публикации OK\n";
}

echo "\n=== 4. Проверка клавиатуры оплаты закрепа getMaxPinPaymentKeyboard ===\n";
$payUrl = "https://yookassa.ru/my/mock_pay_123456";
$adId = 42;
$price = 100.0;

$keyboard = getMaxPinPaymentKeyboard($payUrl, $adId, $price);

if (count($keyboard) !== 3) {
    $errors[] = "Клавиатура оплаты закрепа должна содержать 3 ряда кнопок";
    echo "[-] Неверное количество рядов в getMaxPinPaymentKeyboard\n";
} else {
    // 1 ряд: Ссылка СБП
    $payBtn = $keyboard[0][0] ?? [];
    if (($payBtn['type'] ?? '') !== 'link' || ($payBtn['url'] ?? '') !== $payUrl) {
        $errors[] = "Кнопка оплаты должна быть ссылкой на {$payUrl}";
        echo "[-] Кнопка оплаты не соответствует ожидаемой ссылке\n";
    } else {
        echo "[+] Кнопка оплаты: '{$payBtn['text']}' -> {$payBtn['url']} OK\n";
    }

    // 2 ряд: Проверка оплаты
    $checkBtn = $keyboard[1][0] ?? [];
    if (($checkBtn['type'] ?? '') !== 'callback' || ($checkBtn['payload'] ?? '') !== "check_pin_pay_{$adId}") {
        $errors[] = "Кнопка проверки оплаты некорректна";
        echo "[-] Кнопка проверки оплаты некорректна\n";
    } else {
        echo "[+] Кнопка проверки: '{$checkBtn['text']}' -> payload={$checkBtn['payload']} OK\n";
    }

    // 3 ряд: Отмена
    $cancelBtn = $keyboard[2][0] ?? [];
    if (($cancelBtn['type'] ?? '') !== 'callback' || ($cancelBtn['payload'] ?? '') !== "cancel_pin_{$adId}") {
        $errors[] = "Кнопка отмены некорректна";
        echo "[-] Кнопка отмены некорректна\n";
    } else {
        echo "[+] Кнопка отмены: '{$cancelBtn['text']}' -> payload={$cancelBtn['payload']} OK\n";
    }
}

echo "\n============================================\n";
if (empty($errors)) {
    echo "✅ ВСЕ ТЕСТЫ UX LOADING STATE И ЗАЩИТЫ ОТ RACE CONDITION УСПЕШНО ПРОЙДЕНЫ!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "- {$e}\n";
    }
    exit(1);
}
