<?php
/**
 * tests/test_pinned_post_service.php
 * Автономный CLI-тест сервиса управления слотами платных закрепов, тарифов, клавиатур и методов БД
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

echo "=== 1. Проверка методов БД для платных закрепов в Db.php ===\n";
$dbRef = new ReflectionClass('Db');
$expectedDbMethods = [
    'isPinSlotAvailable',
    'getActivePin',
    'reservePinSlot',
    'cancelPinReservation',
    'setPinPaid',
    'activatePin',
    'getExpiredPins',
    'markPinExpired',
    'getAdByMcpPaymentId',
    'addAdPhoto',
    'getAdPhotos',
];

foreach ($expectedDbMethods as $m) {
    if (!$dbRef->hasMethod($m)) {
        $errors[] = "Метод Db::{$m} отсутствует";
        echo "[-] Db::{$m} отсутствует\n";
    } else {
        echo "[+] Db::{$m} OK\n";
    }
}

// Проверка сигнатуры addAdPhoto
$photoMethodRef = $dbRef->getMethod('addAdPhoto');
$photoParams = $photoMethodRef->getParameters();
if (count($photoParams) < 3 || $photoParams[2]->getName() !== 'photo_url') {
    $errors[] = "Метод Db::addAdPhoto должен поддерживать 3-й параметр photo_url";
    echo "[-] Db::addAdPhoto сигнатура некорректна\n";
} else {
    echo "[+] Db::addAdPhoto(ad_id, photo_id, ?photo_url = null) OK\n";
}

echo "\n=== 2. Проверка сервиса PinnedPostService и тарифов ===\n";
$service = new PinnedPostService();
$tariffs = $service->getTariffs();

if (count($tariffs) !== 3) {
    $errors[] = "Количество тарифов должно быть ровно 3 (6, 12, 24 ч)";
} else {
    echo "[+] Получено " . count($tariffs) . " тарифа закрепа OK\n";
}

foreach ([6, 12, 24] as $h) {
    $t = $service->getTariff($h);
    if (!$t || $t['hours'] !== $h || empty($t['price']) || empty($t['label'])) {
        $errors[] = "Тариф на {$h} ч некорректен: " . json_encode($t);
        echo "[-] Тариф {$h} ч FAILED\n";
    } else {
        echo "[+] Тариф {$h} ч: {$t['price']} ₽ ({$t['label']}) OK\n";
    }
}

echo "\n=== 3. Проверка методов pinMessage и unpinMessage в MaxApiClient ===\n";
$apiRef = new ReflectionClass('MaxApiClient');
if (!$apiRef->hasMethod('pinMessage')) {
    $errors[] = "Метод MaxApiClient::pinMessage отсутствует";
    echo "[-] MaxApiClient::pinMessage отсутствует\n";
} else {
    echo "[+] MaxApiClient::pinMessage OK\n";
}

if (!$apiRef->hasMethod('unpinMessage')) {
    $errors[] = "Метод MaxApiClient::unpinMessage отсутствует";
    echo "[-] MaxApiClient::unpinMessage отсутствует\n";
} else {
    echo "[+] MaxApiClient::unpinMessage OK\n";
}

if (!$apiRef->hasMethod('downloadFileBinary')) {
    $errors[] = "Метод MaxApiClient::downloadFileBinary отсутствует";
    echo "[-] MaxApiClient::downloadFileBinary отсутствует\n";
} else {
    echo "[+] MaxApiClient::downloadFileBinary OK\n";
}

echo "\n=== 4. Проверка генерации клавиатур (keyboard.php) ===\n";
// 4.1. Меню выбора тарифа
$adId = 777;
$choiceKb = getMaxPinChoiceKeyboard($adId, $tariffs);
$choicePayloads = [];
foreach ($choiceKb as $row) {
    foreach ($row as $btn) {
        $choicePayloads[] = $btn['payload'] ?? '';
    }
}

if (!in_array("pin_select_free_{$adId}", $choicePayloads, true)) {
    $errors[] = "Кнопка бесплатной публикации отсутствует в getMaxPinChoiceKeyboard";
    echo "[-] Кнопка pin_select_free_{$adId} отсутствует\n";
} else {
    echo "[+] Кнопка '🆓 Опубликовать бесплатно' OK\n";
}

if (!in_array("pin_select_{$adId}_6", $choicePayloads, true) ||
    !in_array("pin_select_{$adId}_12", $choicePayloads, true) ||
    !in_array("pin_select_{$adId}_24", $choicePayloads, true)) {
    $errors[] = "Кнопки выбора тарифов отсутствуют в getMaxPinChoiceKeyboard";
    echo "[-] Кнопки тарифов закрепа отсутствуют\n";
} else {
    echo "[+] Кнопки тарифов закрепов (6ч, 12ч, 24ч) присутствуют OK\n";
}

// 4.2. Меню оплаты закрепа
$payUrl = 'https://yookassa.ru/my/mock_confirm';
$payKb = getMaxPinPaymentKeyboard($payUrl, $adId);
$payFound = false;
$checkFound = false;
$cancelFound = false;

foreach ($payKb as $row) {
    foreach ($row as $btn) {
        if (($btn['type'] ?? '') === 'link' && ($btn['url'] ?? '') === $payUrl) {
            $payFound = true;
        }
        if (($btn['payload'] ?? '') === "check_pin_pay_{$adId}") {
            $checkFound = true;
        }
        if (($btn['payload'] ?? '') === "cancel_pin_{$adId}") {
            $cancelFound = true;
        }
    }
}

if (!$payFound || !$checkFound || !$cancelFound) {
    $errors[] = "getMaxPinPaymentKeyboard не содержит необходимых кнопок (оплата, проверка, отмена)";
    echo "[-] getMaxPinPaymentKeyboard FAILED\n";
} else {
    echo "[+] getMaxPinPaymentKeyboard: ссылка ЮKassa, проверка и отмена OK\n";
}

// 4.3. Карточка модератора с кнопкой публикации и закрепа
$adminKbPaid = getMaxAdminCardKeyboard($adId, '12345', false, 1, 'paid');
$hasPinPublishBtn = false;
foreach ($adminKbPaid as $row) {
    foreach ($row as $btn) {
        if (($btn['payload'] ?? '') === "cmd_pin_publish_{$adId}") {
            $hasPinPublishBtn = true;
        }
    }
}

if (!$hasPinPublishBtn) {
    $errors[] = "getMaxAdminCardKeyboard при pinStatus='paid' не содержит кнопку cmd_pin_publish_{$adId}";
    echo "[-] cmd_pin_publish_{$adId} отсутствует в карточке админа\n";
} else {
    echo "[+] Карточка админа при pinStatus='paid' содержит кнопку '📌 Опубликовать и закрепить' OK\n";
}

echo "\n=== 5. Проверка форматирования карточки админа (formatAdminCardPost) ===\n";
$mockAd = [
    'id'                 => $adId,
    'chat_id'            => '12345',
    'firstname'          => 'Иван',
    'lastname'           => 'Иванов',
    'username'           => 'ivanov',
    'phone'              => '+79991112233',
    'text'               => 'Продам диван',
    'date'               => '2026-11-22 12:00:00',
    'pin_status'         => 'paid',
    'pin_duration_hours' => 6,
    'pin_price'          => 100.00,
    'pin_until'          => '2026-11-22 18:00:00',
    'user_stats'         => ['count_3days' => 1, 'count_total' => 1],
];

$cardText = formatAdminCardPost($mockAd, 2, 'moderation');
if (!str_contains($cardText, 'ОПЛАЧЕН ЗАКРЕП (6 ч / 100 ₽)')) {
    $errors[] = "formatAdminCardPost не содержит строку 'ОПЛАЧЕН ЗАКРЕП (6 ч / 100 ₽)': " . $cardText;
    echo "[-] formatAdminCardPost для paid pin FAILED\n";
} else {
    echo "[+] formatAdminCardPost отображает '💰 Оплата: 📌 ОПЛАЧЕН ЗАКРЕП (6 ч / 100 ₽)' OK\n";
}

$pinnedCardText = formatAdminCardPost($mockAd, 2, 'pinned');
if (!str_contains($pinnedCardText, 'ОПУБЛИКОВАНО И ЗАКРЕПЛЕНО В ТОПЕ КАНАЛА')) {
    $errors[] = "formatAdminCardPost для pinned статуса не содержит заголовок закрепа";
    echo "[-] formatAdminCardPost для pinned FAILED\n";
} else {
    echo "[+] formatAdminCardPost для pinned статуса OK\n";
}

echo "\n============================================\n";
if (!empty($errors)) {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n" . implode("\n", $errors) . "\n";
    exit(1);
} else {
    echo "✅ ВСЕ ТЕСТЫ PINNED POST SERVICE И МЕТОДОВ ЗАКРЕПА УСПЕШНО ПРОЙДЕНЫ!\n";
    exit(0);
}
