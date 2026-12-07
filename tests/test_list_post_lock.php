<?php
/**
 * test_list_post_lock.php — Проверка безопасного определения директории locks/ и обработки lock-файла в list_post.php
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/../func.lib.php';

$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'test_list_post_lock_' . uniqid('', true);
if (!@mkdir($tmpRoot, 0775, true)) {
    echo "[-] Не удалось создать временную директорию для теста: {$tmpRoot}\n";
    exit(1);
}

$cleanupDirs = [$tmpRoot];
$cleanupFiles = [];

try {
    echo "=== Тест 1: Доступная основная директория locks/ ===\n";
    $primaryOk = $tmpRoot . DIRECTORY_SEPARATOR . 'locks_ok';
    $resolvedOk = resolveCronLockDir($primaryOk, '/var/www/html/anapa_baraholka', $tmpRoot);
    if ($resolvedOk === rtrim($primaryOk, '/\\') . DIRECTORY_SEPARATOR && is_dir($resolvedOk)) {
        echo "[+] Используется основная директория: {$resolvedOk}\n";
    } else {
        echo "[-] Ошибка: ожидалась основная директория, получено: " . var_export($resolvedOk, true) . "\n";
        exit(1);
    }

    echo "=== Тест 2: Недоступная основная директория -> fallback в temp ===\n";
    // Создаём обычный файл на месте родителя, чтобы mkdir(..., true) гарантированно не сработал без прав/возможности
    $blockingFile = $tmpRoot . DIRECTORY_SEPARATOR . 'not_a_dir';
    file_put_contents($blockingFile, 'blocker');
    $cleanupFiles[] = $blockingFile;

    $primaryBlocked = $blockingFile . DIRECTORY_SEPARATOR . 'locks';
    $tempArea = $tmpRoot . DIRECTORY_SEPARATOR . 'temp_area';
    @mkdir($tempArea, 0775, true);

    $resolvedFallbackA = resolveCronLockDir($primaryBlocked, '/var/www/html/anapa_baraholka', $tempArea);
    if ($resolvedFallbackA !== null && str_starts_with($resolvedFallbackA, $tempArea) && is_dir($resolvedFallbackA)) {
        echo "[+] При недоступности основной директории сработал fallback: {$resolvedFallbackA}\n";
    } else {
        echo "[-] Ошибка: fallback не сработал: " . var_export($resolvedFallbackA, true) . "\n";
        exit(1);
    }

    echo "=== Тест 3: Изоляция fallback-директорий для разных ботов ===\n";
    $resolvedFallbackB = resolveCronLockDir($primaryBlocked, '/var/www/html/other_bot', $tempArea);
    if ($resolvedFallbackB !== null && $resolvedFallbackB !== $resolvedFallbackA) {
        echo "[+] Директории разных ботов изолированы: {$resolvedFallbackA} != {$resolvedFallbackB}\n";
    } else {
        echo "[-] Ошибка: fallback-директории разных ботов совпали или пусты\n";
        exit(1);
    }

    echo "=== Тест 4: Недоступны и основная, и временная директория -> null без фатала ===\n";
    $resolvedNull = resolveCronLockDir($primaryBlocked, '/var/www/html/anapa_baraholka', $blockingFile);
    if ($resolvedNull === null) {
        echo "[+] При недоступности обеих директорий возвращён null\n";
    } else {
        echo "[-] Ошибка: ожидался null, получено: " . var_export($resolvedNull, true) . "\n";
        exit(1);
    }

    echo "=== Тест 5: Проверка list_post.php на использование resolveCronLockDir и безопасного touch ===\n";
    $listPostCode = file_get_contents(__DIR__ . '/../list_post.php');
    if (
        str_contains($listPostCode, 'resolveCronLockDir(') &&
        str_contains($listPostCode, '!@touch($lockFile)') &&
        str_contains($listPostCode, 'fwrite(STDERR')
    ) {
        echo "[+] list_post.php использует resolveCronLockDir и безопасную обработку ошибок lock-файла\n";
    } else {
        echo "[-] Ошибка: list_post.php не обновлён под безопасную работу с locks/\n";
        exit(1);
    }

    echo "ВСЕ ТЕСТЫ ПРОЙДЕНЫ УСПЕШНО!\n";
} finally {
    // Рекурсивная очистка временных файлов теста
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($tmpRoot, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getRealPath());
        } else {
            @unlink($item->getRealPath());
        }
    }
    @rmdir($tmpRoot);
}
