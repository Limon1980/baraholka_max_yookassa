<?php
/**
 * tests/test_ai_advisory_card.php — Тестирование формирования карточки администратора
 * с вердиктами ИИ в режиме советника (Advisory Mode) и проверка валидности HTML.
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

function assertCardTest(bool $condition, string $title, ?string $detail = null): void {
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
echo "  ТЕСТИРОВАНИЕ АДМИНСКОЙ КАРТОЧКИ В РЕЖИМЕ СОВЕТНИКА ИИ\n";
echo "====================================================================\n\n";

$baseAd = [
    'id'        => 777,
    'chat_id'   => '100200300',
    'firstname' => 'Иван',
    'lastname'  => 'Иванов',
    'username'  => 'ivan_test',
    'phone'     => '+79141112233',
    'text'      => 'Продам диван б/у в отличном состоянии <без торга> & самовывоз.',
    'date'      => '2026-03-31 15:00:00',
];

// --- 1. Тест карточки для КОММЕРЧЕСКОГО объявления ---
echo "--- 1. Вердикт КОММЕРЦИЯ (commercial) ---\n";
$commercialAi = [
    'verdict'    => 'commercial',
    'is_safe'    => true,
    'confidence' => 0.94,
    'category'   => 'services',
    'reason'     => 'Реклама платных услуг по ремонту бытовой техники <с гарантией>',
];
$cardCommercial = formatAdminCardPost($baseAd, 2, 'moderation', null, null, $commercialAi);

assertCardTest(str_contains($cardCommercial, '🤖 <b>Вердикт ИИ (gemini-2.5-flash-lite):</b>'), "Содержит заголовок вердикта ИИ");
assertCardTest(str_contains($cardCommercial, '• Тип: 💼 КОММЕРЦИЯ (уверенность 94%)'), "Содержит тип КОММЕРЦИЯ с процентом уверенности");
assertCardTest(str_contains($cardCommercial, '• Причина: Реклама платных услуг'), "Содержит причину");
assertCardTest(str_contains($cardCommercial, '• Безопасность: ✅ Нарушений не выявлено'), "Содержит отметку безопасности");
assertCardTest(str_contains($cardCommercial, '&lt;с гарантией&gt;'), "HTML-экранирование спецсимволов в причине корректно (&lt;...&gt;)");

// --- 2. Тест карточки для ЧАСТНОГО объявления ---
echo "\n--- 2. Вердикт ЧАСТНОЕ (free) ---\n";
$freeAi = [
    'verdict'    => 'free',
    'is_safe'    => true,
    'confidence' => 0.98,
    'category'   => 'used_goods',
    'reason'     => 'Продажа личной б/у вещи',
];
$cardFree = formatAdminCardPost($baseAd, 1, 'moderation', null, null, $freeAi);

assertCardTest(str_contains($cardFree, '🤖 <b>Вердикт ИИ:</b>'), "Содержит заголовок вердикта ИИ");
assertCardTest(str_contains($cardFree, '• Тип: 🟢 ЧАСТНОЕ (уверенность 98%)'), "Содержит тип ЧАСТНОЕ с уверенностью 98%");
assertCardTest(str_contains($cardFree, '• Безопасность: ✅ Нарушений не выявлено'), "Содержит статус безопасности");

// --- 3. Тест карточки для ЗАПРЕЩЕННОГО объявления ---
echo "\n--- 3. Вердикт ЗАПРЕЩЕННЫЙ КОНТЕНТ (banned) ---\n";
$bannedAi = [
    'verdict'    => 'banned',
    'is_safe'    => false,
    'confidence' => 0.99,
    'category'   => 'other',
    'reason'     => 'Обнаружены признаки подделки документов и дипломов',
];
$cardBanned = formatAdminCardPost($baseAd, 0, 'moderation', null, null, $bannedAi);

assertCardTest(str_contains($cardBanned, '• ВНИМАНИЕ: 🚫 ЗАПРЕЩЕННЫЙ КОНТЕНТ!'), "Содержит предупреждение о запрещенном контенте");
assertCardTest(str_contains($cardBanned, '• Причина: Обнаружены признаки подделки'), "Содержит причину блокировки");

// --- 4. Тест карточки при ошибке ИИ ---
echo "\n--- 4. Ошибка проверки ИИ (error) ---\n";
$errorAi = [
    'verdict' => 'error',
    'reason'  => 'Таймаут соединения',
];
$cardError = formatAdminCardPost($baseAd, 0, 'moderation', null, null, $errorAi);
assertCardTest(str_contains($cardError, '🤖 <b>Вердикт ИИ:</b> ⚠ Ошибка проверки (Таймаут соединения)'), "Корректно выводит ошибку");

// --- 5. Тест карточки без ИИ (обратная совместимость) ---
echo "\n--- 5. Карточка без ИИ (обычный режим) ---\n";
$cardPlain = formatAdminCardPost($baseAd, 1, 'moderation');
assertCardTest(!str_contains($cardPlain, 'Вердикт ИИ'), "Обычная карточка не содержит блок ИИ");
assertCardTest(str_contains($cardPlain, '👤 <b>Автор:</b> Иван Иванов (@ivan_test)'), "Содержит стандартные реквизиты автора");

// --- 6. Проверка валидности HTML тегов в карточке ---
echo "\n--- 6. Валидация HTML-тегов карточки ---\n";
function validateHtmlTags(string $html): bool {
    // Проверяем сбалансированность тегов <b> и </b>
    $openCount = substr_count($html, '<b>');
    $closeCount = substr_count($html, '</b>');
    return $openCount === $closeCount;
}

assertCardTest(validateHtmlTags($cardCommercial), "HTML теги в commercial карточке сбалансированы");
assertCardTest(validateHtmlTags($cardFree), "HTML теги в free карточке сбалансированы");
assertCardTest(validateHtmlTags($cardBanned), "HTML теги в banned карточке сбалансированы");
assertCardTest(validateHtmlTags($cardPlain), "HTML теги в обычной карточке сбалансированы");

echo "\n====================================================================\n";
echo "ИТОГ: Проверок: {$totalChecks}, Успешно: {$passedChecks}, Ошибок: " . count($errors) . "\n";
if (empty($errors)) {
    echo "🎉 ВСЕ ПРОВЕРКИ АДМИНСКОЙ КАРТОЧКИ СОВЕТНИКА ПРОЙДЕНЫ УСПЕШНО!\n";
    exit(0);
} else {
    echo "❌ ОБНАРУЖЕНЫ ОШИБКИ:\n";
    foreach ($errors as $e) {
        echo "  - {$e}\n";
    }
    exit(1);
}
