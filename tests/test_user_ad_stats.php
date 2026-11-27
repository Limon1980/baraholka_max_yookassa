<?php
/**
 * tests/test_user_ad_stats.php — Тестирование отображения статистики активности автора
 * (за 3 дня / за все время) в карточке модерации объявлений для администратора.
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../func.lib.php';

$totalChecks = 0;
$passedChecks = 0;
$errors = [];

function assertStatsTest(bool $condition, string $title, ?string $detail = null): void {
    global $totalChecks, $passedChecks, $errors;
    $totalChecks++;
    if ($condition) {
        $passedChecks++;
        echo "  [PASS] {$title}\n";
    } else {
        $msg = "FAIL: {$title}" . ($detail ? " ({$detail})" : "");
        $errors[] = $msg;
        echo "  [-] {$msg}\n";
    }
}

echo "====================================================================\n";
echo "  ТЕСТИРОВАНИЕ СТАТИСТИКИ АКТИВНОСТИ АВТОРА В АДМИНСКОЙ КАРТОЧКЕ\n";
echo "====================================================================\n\n";

$baseAd = [
    'id'        => 142,
    'chat_id'   => '12345678',
    'firstname' => 'Иван',
    'lastname'  => 'Иванов',
    'username'  => 'ivanov',
    'phone'     => '+79991234567',
    'text'      => 'Продам велосипед в отличном состоянии.',
    'date'      => '2026-11-16 10:30:00',
];

// --- 1. Тест: Новый пользователь (1 / 1) ---
echo "--- 1. Новый пользователь (1 за 3 дня / 1 всего) ---\n";
$statsNew = ['count_3days' => 1, 'count_total' => 1];
$cardNew = formatAdminCardPost($baseAd, 2, 'moderation', null, null, null, $statsNew);

assertStatsTest(str_contains($cardNew, '📊 <b>Объяв.:</b> 1 / 1 (3д/все)'), "Содержит строку активности '1 / 1 (3д/все)'");
// Проверка строгого порядка: Автор -> Объявления -> ID автора
$expectedSequenceNew = "👤 <b>Автор:</b> Иван Иванов (@ivanov)\n📊 <b>Объяв.:</b> 1 / 1 (3д/все)\n🆔 <b>ID автора:</b> /reply_12345678";
assertStatsTest(str_contains($cardNew, $expectedSequenceNew), "Строка статистики расположена строго под строкой автора и перед ID автора");

// --- 2. Тест: Автор без никнейма (нет) ---
echo "\n--- 2. Автор без никнейма в MAX: вывод '(нет)' ---\n";
$adNoUsername = [
    'id'        => 376,
    'chat_id'   => '100000002',
    'firstname' => 'User',
    'lastname'  => 'Test',
    'username'  => '',
    'phone'     => '+79991234567',
    'text'      => 'Инструкция по подаче объявления.',
    'date'      => '2026-11-16 00:33:15',
];
$cardNoUser = formatAdminCardPost($adNoUsername, 1, 'rejected', null, '2026-11-16 00:35:54', null, ['count_3days' => 1, 'count_total' => 34]);
assertStatsTest(str_contains($cardNoUser, '👤 <b>Автор:</b> User Test (нет)'), "При отсутствии username выводится 'Автор: User Test (нет)'");
assertStatsTest(str_contains($cardNoUser, '📊 <b>Объяв.:</b> 1 / 34 (3д/все)'), "Содержит компактную строку 'Объяв.: 1 / 34 (3д/все)'");

// --- 3. Тест: Активный продавец (3 / 10) ---
echo "\n--- 3. Активный продавец (3 за 3 дня / 10 всего) ---\n";
$statsActive = ['count_3days' => 3, 'count_total' => 10];
$cardActive = formatAdminCardPost($baseAd, 1, 'moderation', null, null, null, $statsActive);

assertStatsTest(str_contains($cardActive, '📊 <b>Объяв.:</b> 3 / 10 (3д/все)'), "Содержит строку активности '3 / 10 (3д/все)'");

// --- 4. Тест: Подозрительный спамер / перекупщик (14 / 89) ---
echo "\n--- 4. Высокая активность / спам (14 за 3 дня / 89 всего) ---\n";
$statsSpam = ['count_3days' => 14, 'count_total' => 89];
$cardSpam = formatAdminCardPost($baseAd, 5, 'moderation', null, null, null, $statsSpam);

assertStatsTest(str_contains($cardSpam, '📊 <b>Объяв.:</b> 14 / 89 (3д/все)'), "Содержит строку активности '14 / 89 (3д/все)'");

// --- 5. Тест: Передача статистики через поле adInfo['user_stats'] ---
echo "\n--- 5. Передача через adInfo['user_stats'] ---\n";
$adWithUserStats = $baseAd;
$adWithUserStats['user_stats'] = ['count_3days' => 2, 'count_total' => 7];
$cardFromAdInfo = formatAdminCardPost($adWithUserStats, 0, 'moderation');

assertStatsTest(str_contains($cardFromAdInfo, '📊 <b>Объяв.:</b> 2 / 7 (3д/все)'), "Корректно подхватывает статистику из \$adInfo['user_stats']");

// --- 6. Тест: Передача через поля adInfo['count_3days'] и adInfo['count_total'] ---
echo "\n--- 6. Передача через adInfo['count_3days'] и count_total ---\n";
$adWithFlatCounts = $baseAd;
$adWithFlatCounts['count_3days'] = 4;
$adWithFlatCounts['count_total'] = 15;
$cardFromFlatCounts = formatAdminCardPost($adWithFlatCounts, 1, 'moderation');

assertStatsTest(str_contains($cardFromFlatCounts, '📊 <b>Объяв.:</b> 4 / 15 (3д/все)'), "Корректно подхватывает статистику из \$adInfo['count_3days'] и count_total");

// --- 7. Тест: Карточка без переданной статистики и без доступной БД (userStats = null) ---
echo "\n--- 7. Карточка при userStats = null и отключенной БД ---\n";
$adWithoutStats = $baseAd;
// Вызываем без $userStats (должен безопасно отработать без исключений и фатальных ошибок)
$cardNoStats = formatAdminCardPost($adWithoutStats, 2, 'moderation', null, null, null, null);

assertStatsTest(!empty($cardNoStats), "Карточка успешно сгенерирована без фатальных ошибок");
assertStatsTest(str_contains($cardNoStats, '👤 <b>Автор:</b> Иван Иванов (@ivanov)'), "Карточка содержит имя автора");
assertStatsTest(str_contains($cardNoStats, '🆔 <b>ID автора:</b> /reply_12345678'), "Карточка содержит ID автора");

// --- 8. Тест: Корректность отображения во всех статусах карточки ---
echo "\n--- 8. Отображение статистики в разных статусах карточки ---\n";
$cardQueue = formatAdminCardPost($baseAd, 1, 'queue', 3, '2026-11-16 11:00:00', null, $statsActive);
assertStatsTest(str_contains($cardQueue, '📊 <b>Объяв.:</b> 3 / 10 (3д/все)') && str_contains($cardQueue, '📥 <b>В ОЧЕРЕДИ НА ПУБЛИКАЦИЮ (#142) | Позиция: 3</b>'), "Статус 'queue': статистика отображается");

$cardPublished = formatAdminCardPost($baseAd, 1, 'published', null, '2026-11-16 11:05:00', null, $statsActive);
assertStatsTest(str_contains($cardPublished, '📊 <b>Объяв.:</b> 3 / 10 (3д/все)') && str_contains($cardPublished, '✅ <b>ОПУБЛИКОВАНО В КАНАЛЕ (#142)</b>'), "Статус 'published': статистика отображается");

$cardRejected = formatAdminCardPost($baseAd, 1, 'rejected', null, '2026-11-16 11:10:00', null, $statsActive);
assertStatsTest(str_contains($cardRejected, '📊 <b>Объяв.:</b> 3 / 10 (3д/все)') && str_contains($cardRejected, '🚫 <b>ОТКЛОНЕНО / УДАЛЕНО (#142)</b>'), "Статус 'rejected': статистика отображается");

$cardCancelled = formatAdminCardPost($baseAd, 1, 'cancelled', null, '2026-11-16 11:15:00', null, $statsActive);
assertStatsTest(str_contains($cardCancelled, '📊 <b>Объяв.:</b> 3 / 10 (3д/все)') && str_contains($cardCancelled, '🚫 <b>ОТМЕНЕНО АВТОРОМ (#142)</b>'), "Статус 'cancelled': статистика отображается");

// --- 9. Тест: Баланс HTML-тегов ---
echo "\n--- 9. Проверка баланса HTML-тегов <b> и </b> ---\n";
$openB = substr_count($cardActive, '<b>');
$closeB = substr_count($cardActive, '</b>');
assertStatsTest($openB === $closeB, "Теги <b> и </b> сбалансированы ({$openB} открывающих, {$closeB} закрывающих)");

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ПРОВЕРКИ СТАТИСТИКИ АКТИВНОСТИ АВТОРА ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
