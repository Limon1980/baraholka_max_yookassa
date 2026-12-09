<?php
/**
 * scripts/import_parsed_ads.php — Автономный CLI-импортер спарсенных объявлений из cache/parser_inbox/.
 *
 * Логика работы:
 * 1. Проверяет PARSER_ENABLED === true и устанавливает lock-файл.
 * 2. Сканирует cache/parser_inbox/*.json в хронологическом порядке.
 * 3. Проверяет дубли в base_baraholka по (source_channel, source_message_id).
 * 4. Очищает текст через cleanParsedAdText() и извлекает телефон через get_phone().
 * 5. При PARSER_AI_FILTER === true фильтрует запрещённый контент и стороннюю рекламу через AiModerator.
 * 6. Перезаливает медиафайлы в MAX от имени нашего бота через MaxApiClient::uploadFile().
 * 7. Сохраняет объявление в base_baraholka (source_type = 'parser') и ставит в очередь или отправляет админу.
 * 8. Удаляет обработанный JSON и временные медиафайлы (при критической ошибке переносит JSON в cache/parser_failed/).
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}

require_once __DIR__ . '/../classes/Db.php';
require_once __DIR__ . '/../classes/MaxApiClient.php';
require_once __DIR__ . '/../classes/OpenRouterClient.php';
require_once __DIR__ . '/../classes/AiModerator.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../keyboard.php';

if (!defined('PARSER_ENABLED') || PARSER_ENABLED !== true) {
    exit("Parser importer is disabled (PARSER_ENABLED !== true).\n");
}

$rootDir = dirname(__DIR__);
$primaryLockDir = $rootDir . '/locks/';
$lockDir = resolveCronLockDir($primaryLockDir, $rootDir);
if ($lockDir === null) {
    $errMsg = "[PARSER_ERROR] Не удалось подготовить директорию для lock-файла.";
    maxLog($errMsg, 'parser.log');
    fwrite(STDERR, $errMsg . "\n");
    exit(1);
}

$lockFile = $lockDir . 'cron_parser_import.lock';
if (file_exists($lockFile)) {
    $mtime = @filemtime($lockFile);
    if ($mtime !== false && (time() - $mtime > 600)) {
        @unlink($lockFile);
    } else {
        exit("Parser importer locked: another process is running.\n");
    }
}
if (!@touch($lockFile)) {
    $errMsg = "[PARSER_ERROR] Не удалось создать lock-файл: {$lockFile}";
    maxLog($errMsg, 'parser.log');
    fwrite(STDERR, $errMsg . "\n");
    exit(1);
}

/**
 * Удаляет временные медиафайлы поста
 */
function cleanupMediaFiles(array $mediaFiles, string $parserDir): void {
    foreach ($mediaFiles as $rawPath) {
        $path = resolveParserMediaPath((string)$rawPath, $parserDir);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }
}

/**
 * Разрешает путь к медиафайлу (абсолютный или относительный от scripts/parser/)
 */
function resolveParserMediaPath(string $rawPath, string $parserDir): ?string {
    $rawPath = trim($rawPath);
    if ($rawPath === '') {
        return null;
    }
    if (file_exists($rawPath)) {
        return $rawPath;
    }
    $candidate = $parserDir . DIRECTORY_SEPARATOR . $rawPath;
    if (file_exists($candidate)) {
        return $candidate;
    }
    return null;
}

/**
 * Переносит проблемный JSON в cache/parser_failed/
 */
function moveToFailed(string $jsonFile, string $failedDir): void {
    if (!is_dir($failedDir)) {
        @mkdir($failedDir, 0775, true);
    }
    $target = $failedDir . DIRECTORY_SEPARATOR . basename($jsonFile);
    if (!@rename($jsonFile, $target)) {
        @copy($jsonFile, $target);
        @unlink($jsonFile);
    }
}

try {
    $inboxDir  = $rootDir . '/cache/parser_inbox';
    $failedDir = $rootDir . '/cache/parser_failed';
    $parserDir = __DIR__ . '/parser';

    if (!is_dir($inboxDir)) {
        @unlink($lockFile);
        exit("Inbox directory is empty or missing.\n");
    }

    $files = glob($inboxDir . '/*.json') ?: [];
    if (empty($files)) {
        @unlink($lockFile);
        exit("No parsed ads to import.\n");
    }

    // Сортируем от старых к новым
    usort($files, static fn(string $a, string $b): int => (@filemtime($a) ?: 0) <=> (@filemtime($b) ?: 0));

    $db = Db::getInstance();
    if (!$db->isConnected()) {
        throw new RuntimeException('Ошибка подключения к БД: ' . $db->getLastError());
    }

    $maxClient = new MaxApiClient();
    $aiEnabled = defined('PARSER_AI_FILTER') && PARSER_AI_FILTER === true
        && defined('OPENROUTER_API_KEY')
        && !empty(OPENROUTER_API_KEY)
        && OPENROUTER_API_KEY !== 'YOUR_OPENROUTER_KEY';
    $aiModerator = $aiEnabled ? new AiModerator() : null;

    $autoQueue = defined('PARSER_AUTO_QUEUE') ? (bool)PARSER_AUTO_QUEUE : true;
    $importedCount = 0;

    foreach ($files as $jsonFile) {
        $rawContent = @file_get_contents($jsonFile);
        $data = is_string($rawContent) ? json_decode($rawContent, true) : null;

        if (!is_array($data)) {
            maxLog("[PARSER_WARN] Битый JSON: " . basename($jsonFile), 'parser.log');
            moveToFailed($jsonFile, $failedDir);
            continue;
        }

        $sourceChannel   = trim((string)($data['source_channel'] ?? ''));
        $sourceMessageId = trim((string)($data['source_message_id'] ?? ''));
        $rawText         = (string)($data['text'] ?? '');
        $stripPatterns   = is_array($data['strip_patterns'] ?? null) ? $data['strip_patterns'] : [];
        $mediaFiles      = is_array($data['media_files'] ?? null) ? $data['media_files'] : [];

        if ($sourceChannel === '' || $sourceMessageId === '') {
            maxLog("[PARSER_WARN] Неполные метаданные источника в " . basename($jsonFile), 'parser.log');
            moveToFailed($jsonFile, $failedDir);
            continue;
        }

        // Проверка дублей в БД
        if ($db->isParsedMessageExists($sourceChannel, $sourceMessageId)) {
            maxLog("[PARSER_SKIP] Дубль {$sourceChannel}/{$sourceMessageId}", 'parser.log');
            cleanupMediaFiles($mediaFiles, $parserDir);
            @unlink($jsonFile);
            continue;
        }

        // Очистка текста
        $cleanText = cleanParsedAdText($rawText, $stripPatterns);
        if ($cleanText === '' || empty($mediaFiles)) {
            maxLog("[PARSER_SKIP] Пост {$sourceChannel}/{$sourceMessageId} без текста или фото", 'parser.log');
            cleanupMediaFiles($mediaFiles, $parserDir);
            @unlink($jsonFile);
            continue;
        }

        // Пропускаем посты со ссылками
        if (hasExternalLinks($cleanText)) {
            maxLog("[PARSER_SKIP] Пост {$sourceChannel}/{$sourceMessageId} содержит ссылку", 'parser.log');
            cleanupMediaFiles($mediaFiles, $parserDir);
            @unlink($jsonFile);
            continue;
        }

        // Пропускаем посты без номера телефона
        $phone = get_phone($cleanText) ?? '';
        if ($phone === '') {
            maxLog("[PARSER_SKIP] Пост {$sourceChannel}/{$sourceMessageId} без номера телефона", 'parser.log');
            cleanupMediaFiles($mediaFiles, $parserDir);
            @unlink($jsonFile);
            continue;
        }

        // Фильтрация через ИИ при включённом PARSER_AI_FILTER
        if ($aiModerator !== null && $cleanText !== '') {
            $aiResult = $aiModerator->analyzeAdText($cleanText, $phone !== '' ? $phone : null);
            $verdict  = (string)($aiResult['verdict'] ?? 'free');
            $reason   = (string)($aiResult['reason'] ?? '');
            if ($verdict === 'banned') {
                maxLog("[PARSER_AI_REJECT] {$sourceChannel}/{$sourceMessageId}: verdict=banned, reason={$reason}", 'parser.log');
                cleanupMediaFiles($mediaFiles, $parserDir);
                @unlink($jsonFile);
                continue;
            }
        }

        // Перезаливка изображений в MAX от имени нашего бота
        $uploadedTokens = [];
        $photoAttachments = [];
        foreach ($mediaFiles as $rawMediaPath) {
            $resolvedPath = resolveParserMediaPath((string)$rawMediaPath, $parserDir);
            if ($resolvedPath === null) {
                continue;
            }
            $uploadRes = $maxClient->uploadFile($resolvedPath, 'image');
            if (!empty($uploadRes['ok']) && !empty($uploadRes['token'])) {
                $token = (string)$uploadRes['token'];
                $uploadedTokens[] = $token;
                $photoAttachments[] = [
                    'type'    => 'image',
                    'payload' => ['token' => $token],
                ];
            } else {
                maxLog("[PARSER_WARN] Ошибка загрузки фото {$resolvedPath}: " . ($uploadRes['error'] ?? 'unknown'), 'parser.log');
            }
        }

        // Требуем хотя бы одно успешно загруженное фото
        if (empty($uploadedTokens)) {
            maxLog("[PARSER_WARN] Не удалось загрузить ни одного фото для {$sourceChannel}/{$sourceMessageId}", 'parser.log');
            cleanupMediaFiles($mediaFiles, $parserDir);
            moveToFailed($jsonFile, $failedDir);
            continue;
        }

        $postId = $db->createParsedAd([
            'source_channel'    => $sourceChannel,
            'source_message_id' => $sourceMessageId,
            'phone'             => $phone,
            'text'              => $cleanText,
            'moder'             => $autoQueue ? 1 : 0,
        ]);

        if ($postId <= 0) {
            maxLog("[PARSER_ERROR] Не удалось сохранить пост {$sourceChannel}/{$sourceMessageId} в БД.", 'parser.log');
            moveToFailed($jsonFile, $failedDir);
            continue;
        }

        foreach ($uploadedTokens as $token) {
            $db->addAdPhoto($postId, $token);
        }

        if ($autoQueue) {
            $db->addToQueue($postId);
            maxLog("[PARSER_IMPORTED] Пост #{$postId} ({$sourceChannel}/{$sourceMessageId}) добавлен в очередь list_message.", 'parser.log');
        } else {
            $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
            if ($adminUserId !== '' && $adminUserId !== '0') {
                $adInfo = $db->getAdInfo($postId) ?: [
                    'id'          => $postId,
                    'chat_id'     => 'parser',
                    'source_type' => 'parser',
                    'firstname'   => 'Парсер',
                    'username'    => $sourceChannel,
                    'phone'       => $phone,
                    'text'        => $cleanText,
                    'date'        => date('Y-m-d H:i:s'),
                    'pay_type'    => 'free',
                    'pay_status'  => 0,
                ];
                $cardText = formatAdminCardPost($adInfo, count($uploadedTokens), 'moderation');
                $kb = getMaxAdminCardKeyboard($postId, 'parser', false, 0);
                $sendRes = $maxClient->sendMessage($adminUserId, $cardText, $kb, $photoAttachments);
                $adminMid = $sendRes['data']['message']['body']['mid'] ?? null;
                if ($adminMid) {
                    $db->saveAdminCardMessageId($postId, (string)$adminMid);
                }
            }
            maxLog("[PARSER_IMPORTED] Пост #{$postId} ({$sourceChannel}/{$sourceMessageId}) отправлен на модерацию админу.", 'parser.log');
        }

        cleanupMediaFiles($mediaFiles, $parserDir);
        @unlink($jsonFile);
        $importedCount++;
    }

    echo "Imported {$importedCount} parsed ads.\n";
} catch (Throwable $e) {
    maxLog("[PARSER_EXCEPTION] " . $e->getMessage(), 'parser.log');
    fwrite(STDERR, "Parser exception: " . $e->getMessage() . "\n");
    exit(1);
} finally {
    @unlink($lockFile);
}
