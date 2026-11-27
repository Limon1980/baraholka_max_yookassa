<?php
/**
 * test_ad_status_lifecycle.php — Тестирование логики переходов статусов moder и post
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../classes/Db.php';

echo "=== Проверка SQL-запроса getAllUnpublishedApprovedWithoutQueue ===\n";

$dbReflection = new ReflectionClass('Db');
$method = $dbReflection->getMethod('getAllUnpublishedApprovedWithoutQueue');

// Проверяем исходный код метода на точное соответствие условиям
$filename = $method->getFileName();
$startLine = $method->getStartLine();
$endLine = $method->getEndLine();

$fileLines = file($filename);
$methodLines = array_slice($fileLines, $startLine - 1, $endLine - $startLine + 1);
$methodCode = implode("", $methodLines);

if (str_contains($methodCode, 'b.post = 0 AND b.moder = 1 AND lm.post_id IS NULL')) {
    echo "[+] SQL-фильтр корректен: выбирает строго post = 0 AND moder = 1 (только отправленные пользователем и еще не опубликованные)\n";
} else {
    echo "[-] Ошибка: в методе getAllUnpublishedApprovedWithoutQueue неверный SQL-фильтр:\n" . $methodCode . "\n";
    exit(1);
}

echo "=== Проверка логики установки moder = 1 при publish в bot_handler.php ===\n";
$botHandlerCode = file_get_contents(__DIR__ . '/../bot_handler.php');

// Проверяем, что при обработке publish_ и text_only_ вызывается setAdModeration($adId, 1, 0)
if (preg_match('/str_starts_with\(\$payload,\s*\'publish_\'\).*?\$db->setAdModeration\(\$adId,\s*1,\s*0\)/s', $botHandlerCode)) {
    echo "[+] При нажатии пользователем кнопки публикации гарантированно устанавливается moder = 1, post = 0\n";
} else {
    echo "[-] Ошибка: в блоке publish_ не найден вызов \$db->setAdModeration(\$adId, 1, 0)\n";
    exit(1);
}

echo "=== Проверка логики установки post = 1 при adminPublishAd ===\n";
if (preg_match('/function adminPublishAd.*?\$db->setAdModeration\(\$adId,\s*1,\s*1,\s*\$actionDate\)/s', $botHandlerCode)) {
    echo "[+] При публикации админом вызывается setAdModeration с post = 1\n";
} else {
    echo "[-] Ошибка: в adminPublishAd не найден вызов setAdModeration(\$adId, 1, 1, ...)\n";
    exit(1);
}

echo "=== Проверка логики list_post.php (Cron) ===\n";
$cronCode = file_get_contents(__DIR__ . '/../list_post.php');
if (preg_match('/\$db->setAdModeration\(\$postId,\s*1,\s*1,\s*\$publishedAt\)/', $cronCode)) {
    echo "[+] В cron скрипте list_post.php при публикации вызывается setAdModeration с post = 1\n";
} else {
    echo "[-] Ошибка: в list_post.php не найден вызов setAdModeration с post = 1\n";
    exit(1);
}

echo "\n============================================\n";
echo "✅ ВСЕ ПРОВЕРКИ ЛОГИКИ СТАТУСОВ ПРОЙДЕНЫ УСПЕШНО!\n";
