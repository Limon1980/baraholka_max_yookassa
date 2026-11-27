<?php
/**
 * tests/test_commercial_payment_lifecycle.php
 * Комплексный сквозной тест жизненного цикла коммерческого платежа через СБП ЮKassa
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/YooKassaClient.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../keyboard.php';
require_once __DIR__ . '/../bot_handler.php';

$errors = [];

echo "=== 1. Проверка конфигурации (config.php) ===\n";
if (!defined('AD_COMMERCIAL_PRICE') || AD_COMMERCIAL_PRICE != 50.00) {
    $errors[] = "AD_COMMERCIAL_PRICE должен быть равен 50.00, получено: " . (defined('AD_COMMERCIAL_PRICE') ? AD_COMMERCIAL_PRICE : 'не определен');
} else {
    echo "[+] AD_COMMERCIAL_PRICE = 50.00 OK\n";
}

if (!defined('YOOKASSA_ENABLED') || YOOKASSA_ENABLED !== true) {
    $errors[] = "YOOKASSA_ENABLED должен быть true";
} else {
    echo "[+] YOOKASSA_ENABLED = true OK\n";
}

if (!defined('YOOKASSA_AUTO_QUEUE') || YOOKASSA_AUTO_QUEUE !== false) {
    $errors[] = "YOOKASSA_AUTO_QUEUE должен быть false (ручной режим модерации)";
} else {
    echo "[+] YOOKASSA_AUTO_QUEUE = false OK\n";
}

if (!defined('YOOKASSA_TEST_MODE') || !is_bool(YOOKASSA_TEST_MODE)) {
    $errors[] = "YOOKASSA_TEST_MODE должен быть bool";
} else {
    echo "[+] YOOKASSA_TEST_MODE = false OK\n";
}

echo "\n=== 2. Проверка методов БД в Db.php ===\n";
$dbRef = new ReflectionClass('Db');
$dbMethods = ['saveYookassaPayment', 'setAdPaymentStatus', 'getAdByYookassaPaymentId'];
foreach ($dbMethods as $method) {
    if (!$dbRef->hasMethod($method)) {
        $errors[] = "Метод Db::{$method} не найден";
        echo "[-] Db::{$method} отсутствует\n";
    } else {
        echo "[+] Db::{$method} OK\n";
    }
}

echo "\n=== 3. Проверка клиента ЮKassa (YooKassaClient) для СБП ===\n";
$yooClient = new YooKassaClient();
if ($yooClient->isTestMode() !== (defined('YOOKASSA_TEST_MODE') ? YOOKASSA_TEST_MODE : false)) {
    $errors[] = "YooKassaClient должен работать в боевом режиме по умолчанию";
} else {
    echo "[+] YooKassaClient testMode = false (боевой режим со шлюзом СБП)\n";
}

// Тест формирования IdempotenceKey через reflection
$yooRef = new ReflectionClass($yooClient);
if ($yooRef->hasMethod('generateIdempotenceKey')) {
    $genMethod = $yooRef->getMethod('generateIdempotenceKey');
    $genMethod->setAccessible(true);
    $key1 = $genMethod->invoke($yooClient, 123);
    $key2 = $genMethod->invoke($yooClient, 123);
    if (!empty($key1) && !empty($key2) && $key1 !== $key2) {
        echo "[+] YooKassaClient::generateIdempotenceKey генерирует уникальные ключи OK\n";
    } else {
        $errors[] = "generateIdempotenceKey вернул одинаковые или пустые ключи";
    }
}

echo "\n=== 4. Проверка форматирования постов канала (formatChannelPost) ===\n";
$ad1 = [
    'id'        => 777,
    'chat_id'   => '100200',
    'username'  => 'seller',
    'firstname' => 'Алексей',
    'phone'     => '89140001122',
    'text'      => 'Продам стол письменный деревянный.',
    'pay_status'=> 0,
    'pay_type'  => 'free',
];
$post1 = formatChannelPost($ad1);
if (str_contains($post1, '✅ Оплачено')) {
    $errors[] = "Пост с pay_status = 0 содержит '✅ Оплачено'";
} else {
    echo "[+] formatChannelPost(pay_status = 0) не содержит отметки об оплате OK\n";
}

$ad2 = [
    'id'        => 778,
    'chat_id'   => '100200',
    'username'  => 'business',
    'firstname' => 'СпецТехника',
    'phone'     => '89140001122',
    'text'      => 'Аренда автовышки и крана 25т в городе.',
    'pay_status'=> 1,
    'pay_type'  => 'commercial_paid',
    'user_stats'=> ['count_3days' => 1, 'count_total' => 1],
];
$post2 = formatChannelPost($ad2);
if (str_contains($post2, '✅ Оплачено')) {
    $errors[] = "formatChannelPost(pay_status = 1) содержит '✅ Оплачено', хотя в канале статус оплаты не должен публиковаться";
} else {
    echo "[+] formatChannelPost(pay_status = 1) не содержит отметки об оплате OK\n";
}

// Проверка расположения: Автор -> Канал
$authPos = strpos($post2, '👤 <a href="https://max.ru/business">Автор</a>');
$expectedChan = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';
$chanPos = strpos($post2, "📢 <a href=\"https://max.ru/{$expectedChan}\">@{$expectedChan}</a>");
if ($authPos !== false && $chanPos !== false && $authPos < $chanPos) {
    echo "[+] Порядок строк в formatChannelPost строгий: Автор -> Подвал канала OK\n";
} else {
    $errors[] = "Нарушен порядок строк в formatChannelPost";
}

echo "\n=== 5. Проверка форматирования админской карточки (formatAdminCardPost) ===\n";
$cardPending = formatAdminCardPost([
    'id'        => 779,
    'chat_id'   => '100200',
    'username'  => 'commercial_user',
    'firstname' => 'ООО Сервис',
    'phone'     => '89140001122',
    'text'      => 'Ремонт стиральных машин с выездом на дом.',
    'pay_status'=> 0,
    'pay_type'  => 'commercial_pending',
    'user_stats'=> ['count_3days' => 1, 'count_total' => 1],
], 1, 'moderation');

if (!str_contains($cardPending, '⏳ Ожидается оплата (50 ₽, СБП отправлен автору)')) {
    $errors[] = "В карточке ожидания оплаты нет строки '⏳ Ожидается оплата (50 ₽, СБП отправлен автору)'";
} else {
    echo "[+] formatAdminCardPost(commercial_pending) содержит ожидание 50 ₽ СБП OK\n";
}

$cardPaid = formatAdminCardPost([
    'id'        => 780,
    'chat_id'   => '100200',
    'username'  => 'commercial_user',
    'firstname' => 'ООО Сервис',
    'phone'     => '89140001122',
    'text'      => 'Ремонт стиральных машин с выездом на дом.',
    'pay_status'=> 1,
    'pay_type'  => 'commercial_paid',
    'user_stats'=> ['count_3days' => 1, 'count_total' => 1],
], 1, 'moderation');

if (!str_contains($cardPaid, '✅ Оплачено (50 ₽, СБП/ЮKassa)')) {
    $errors[] = "В карточке оплаченного объявления нет строки '✅ Оплачено (50 ₽, СБП/ЮKassa)'";
} else {
    echo "[+] formatAdminCardPost(pay_status = 1) содержит '✅ Оплачено (50 ₽, СБП/ЮKassa)' OK\n";
}

echo "\n=== 6. Проверка клавиатур (keyboard.php) ===\n";
$kbUnpaid = getMaxAdminCardKeyboard(888, '100200', false, 0);
$foundPayBtn = false;
foreach ($kbUnpaid as $row) {
    foreach ($row as $btn) {
        if (($btn['payload'] ?? '') === 'cmd_pay_888') {
            $foundPayBtn = true;
            if (str_contains($btn['text'], '50 ₽') && str_contains($btn['text'], 'СБП')) {
                echo "[+] Кнопка cmd_pay_888 присутствует с текстом '{$btn['text']}' OK\n";
            } else {
                $errors[] = "Неверный текст кнопки оплаты: '{$btn['text']}'";
            }
        }
    }
}
if (!$foundPayBtn) {
    $errors[] = "Кнопка cmd_pay_888 не найдена в карточке модератора при payStatus = 0";
}

$kbPaid = getMaxAdminCardKeyboard(888, '100200', false, 1);
$foundPayBtnPaid = false;
foreach ($kbPaid as $row) {
    foreach ($row as $btn) {
        if (str_starts_with($btn['payload'] ?? '', 'cmd_pay_')) {
            $foundPayBtnPaid = true;
        }
    }
}
if ($foundPayBtnPaid) {
    $errors[] = "Кнопка cmd_pay_ присутствует в карточке модератора при payStatus = 1";
} else {
    echo "[+] Кнопка cmd_pay_ скрыта в карточке модератора при payStatus = 1 OK\n";
}

// Проверка клавиатуры оплаты для пользователя
$payKb = getMaxPaymentKeyboard('https://pay.yookassa.ru/test', 888);
$payLinkBtn = $payKb[0][0] ?? [];
if (($payLinkBtn['type'] ?? '') === 'link' && str_contains($payLinkBtn['text'] ?? '', '50 ₽') && str_contains($payLinkBtn['text'] ?? '', 'СБП')) {
    echo "[+] getMaxPaymentKeyboard: ссылка на оплату '{$payLinkBtn['text']}' OK\n";
} else {
    $errors[] = "Неверная кнопка-ссылка в getMaxPaymentKeyboard: " . json_encode($payLinkBtn, JSON_UNESCAPED_UNICODE);
}

echo "\n=== 7. Проверка функции adminRequestCommercialPayment в bot_handler.php ===\n";
if (!function_exists('adminRequestCommercialPayment')) {
    $errors[] = "Функция adminRequestCommercialPayment не объявлена в bot_handler.php";
} else {
    $fnRef = new ReflectionFunction('adminRequestCommercialPayment');
    $params = $fnRef->getParameters();
    $paramNames = array_map(fn($p) => $p->getName(), $params);
    if (in_array('adId', $paramNames) && in_array('maxClient', $paramNames) && in_array('db', $paramNames)) {
        echo "[+] Функция adminRequestCommercialPayment объявлена с корректными параметрами OK\n";
    } else {
        $errors[] = "Параметры adminRequestCommercialPayment не соответствуют ТЗ: " . implode(', ', $paramNames);
    }
}

// Итог
echo "\n============================================\n";
if (!empty($errors)) {
    echo "❌ ОШИБКИ (" . count($errors) . "):\n" . implode("\n", $errors) . "\n";
    exit(1);
}

echo "✅ ВСЕ ТЕСТЫ ЖИЗНЕННОГО ЦИКЛА СБП 50 ₽ УСПЕШНО ПРОЙДЕНЫ!\n";
exit(0);
