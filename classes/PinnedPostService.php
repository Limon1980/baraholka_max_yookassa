<?php
/**
 * classes/PinnedPostService.php — Сервис управления платными закрепами в канале MAX
 */

if (!defined('MAX_API_URL')) {
    $cfgFile = file_exists(__DIR__ . '/../config.php')
        ? __DIR__ . '/../config.php'
        : __DIR__ . '/../config.sample.php';
    require_once $cfgFile;
}
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/MaxApiClient.php';
require_once __DIR__ . '/YooKassaMcpClient.php';
require_once __DIR__ . '/McpDemoTracer.php';
require_once __DIR__ . '/../func.lib.php';
require_once __DIR__ . '/../keyboard.php';

class PinnedPostService {
    /**
     * Проверка доступности слота для платного закрепа
     */
    public function isSlotAvailable(?Db $db = null): bool {
        if (defined('PIN_SLOT_ENABLED') && !PIN_SLOT_ENABLED) {
            return false;
        }

        $dbInstance = $db ?? Db::getInstance();
        return $dbInstance->isPinSlotAvailable();
    }

    /**
     * Получение сетки тарифов закрепления объявлений
     *
     * @return array<int, array{hours: int, price: float, label: string}>
     */
    public function getTariffs(): array {
        return [
            6  => [
                'hours' => 6,
                'price' => defined('PIN_TARIFF_6H_PRICE') ? (float)PIN_TARIFF_6H_PRICE : 100.00,
                'label' => '6 часов',
            ],
            12 => [
                'hours' => 12,
                'price' => defined('PIN_TARIFF_12H_PRICE') ? (float)PIN_TARIFF_12H_PRICE : 180.00,
                'label' => '12 часов',
            ],
            24 => [
                'hours' => 24,
                'price' => defined('PIN_TARIFF_24H_PRICE') ? (float)PIN_TARIFF_24H_PRICE : 300.00,
                'label' => '24 часа (сутки)',
            ],
        ];
    }

    /**
     * Получение информации о конкретном тарифе
     */
    public function getTariff(int $hours): ?array {
        $tariffs = $this->getTariffs();
        return $tariffs[$hours] ?? null;
    }

    /**
     * Снятие просроченных закрепов в канале (для запуска кроном)
     *
     * @param MaxApiClient $maxClient
     * @param Db $db
     * @return array Список обработанных объявлений
     */
    public function unpinExpired(MaxApiClient $maxClient, Db $db): array {
        $expired = $db->getExpiredPins();
        $processed = [];

        $channelChatId = defined('MAX_CHANNEL_CHAT_ID') ? MAX_CHANNEL_CHAT_ID : 0;

        foreach ($expired as $ad) {
            $adId = (int)$ad['id'];
            $authorChatId = (string)($ad['chat_id'] ?? '');

            // Снятие закрепления через API MAX (DELETE /chats/{chatId}/pin)
            $unpinRes = $maxClient->unpinMessage($channelChatId);

            // Пометка в базе данных как истекшего
            $db->markPinExpired($adId);

            $this->logPin("Снят истекший закреп для объявления #{$adId}. Ответ MAX API: " . json_encode($unpinRes, JSON_UNESCAPED_UNICODE));

            // Отправка уведомления автору в MAX
            if (!empty($authorChatId)) {
                $userMsg = "⌛ <b>Время закрепления вашего объявления #{$adId} в топе канала завершилось.</b>\n\n"
                    . "Объявление продолжает оставаться в общей ленте канала!";
                $keyboard = function_exists('getMaxStartKeyboard') ? getMaxStartKeyboard() : [];
                $maxClient->sendMessage($authorChatId, $userMsg, $keyboard);
            }

            $processed[] = [
                'ad_id'    => $adId,
                'unpinRes' => $unpinRes,
            ];
        }

        return $processed;
    }

    /**
     * Проверка оплаты MCP-закрепа и обработка успешного платежа (для cron и фонового демо-опроса)
     *
     * Соблюдает идемпотентность: если объявление уже в статусе 'paid' или 'active',
     * повторные уведомления пользователю и администратору не отправляются.
     *
     * @return array{status: string, paid: bool, already_processed: bool, payment_id?: string}
     */
    public function checkAndProcessPayment(
        int $adId,
        string|int $chatId = '',
        ?Db $db = null,
        ?MaxApiClient $maxClient = null,
        ?YooKassaMcpClient $mcpClient = null,
        ?McpDemoTracer $tracer = null,
        bool $tracePendingToAdmin = false
    ): array {
        $db = $db ?? Db::getInstance();
        $adInfo = $db->getAdInfo($adId);
        if (!$adInfo) {
            return [
                'status'            => 'not_found',
                'paid'              => false,
                'already_processed' => false,
            ];
        }

        // Защита от повторных уведомлений и дублирования обработки
        $currentPinStatus = (string)($adInfo['pin_status'] ?? '');
        if (in_array($currentPinStatus, ['paid', 'active'], true)) {
            return [
                'status'            => $currentPinStatus,
                'paid'              => true,
                'already_processed' => true,
            ];
        }

        $mcpPaymentId = !empty($adInfo['mcp_payment_id'])
            ? (string)$adInfo['mcp_payment_id']
            : (string)($adInfo['yookassa_payment_id'] ?? '');
        if (trim($mcpPaymentId) === '') {
            return [
                'status'            => 'no_payment_id',
                'paid'              => false,
                'already_processed' => false,
            ];
        }

        $mcpClient = $mcpClient ?? new YooKassaMcpClient();
        $maxClient = $maxClient ?? new MaxApiClient();
        $tracer = $tracer ?? McpDemoTracer::getInstance();

        $paymentData = $mcpClient->getPayment($mcpPaymentId);
        $payStatus = (string)($paymentData['status'] ?? '');

        $mcpStats = $mcpClient->getLastRequestStats();
        $httpCode = (int)($mcpStats['http_code'] ?? 200);
        $durMs = (int)($mcpStats['duration_ms'] ?? 0);

        try {
            $tracer->logPaymentVerify($adId, $mcpPaymentId, $httpCode, $durMs, $payStatus !== '' ? $payStatus : 'pending');
        } catch (\Throwable $e) {
            $this->logPin("Ошибка записи трейса mcp_payment_verify для #{$adId}: " . $e->getMessage());
        }

        $adminUserId = defined('MAX_ADMIN_USER_ID') ? (string)MAX_ADMIN_USER_ID : '';
        $hasAdmin = (!empty($adminUserId) && $adminUserId !== '0');
        $traceToAdmin = (defined('MCP_DEMO_TRACE_TO_ADMIN') && MCP_DEMO_TRACE_TO_ADMIN === true && $hasAdmin);

        if ($payStatus === 'succeeded') {
            $db->setPinPaid($adId);
            $db->setAdModeration($adId, 1, 0);

            $targetChatId = (string)($chatId !== '' ? $chatId : ($adInfo['chat_id'] ?? ''));
            $hours = (int)($adInfo['pin_duration_hours'] ?? 6);

            if ($targetChatId !== '') {
                $successNotice = "✅ <b>Оплата за закреп объявления #{$adId} успешно получена!</b>\n\n"
                    . "Выбранный тариф: <b>{$hours} часов в топе канала</b>.\n"
                    . "Объявление передано администратору для публикации и закрепления в топе.";
                $startKeyboard = function_exists('getMaxStartKeyboard') ? getMaxStartKeyboard() : [];
                $maxClient->sendMessage($targetChatId, $successNotice, $startKeyboard);
            }

            if ($traceToAdmin) {
                try {
                    $verifyCard = $tracer->formatVerifyCard($adId, $mcpPaymentId, $httpCode, $durMs, 'succeeded');
                    $maxClient->sendMessage($adminUserId, $verifyCard);
                } catch (\Throwable $e) {
                    $this->logPin("Ошибка отправки verify-трейса админу для #{$adId}: " . $e->getMessage());
                }
            }

            if ($hasAdmin) {
                $photos = $db->getAdPhotos($adId);
                $updatedAd = $db->getAdInfo($adId) ?: $adInfo;
                $adminText = function_exists('formatAdminCardPost')
                    ? formatAdminCardPost($updatedAd, count($photos), 'moderation', null, null)
                    : "📌 Оплачен закреп объявления #{$adId}";
                $adminAttachments = [];
                foreach ($photos as $p) {
                    $adminAttachments[] = [
                        'type'    => 'image',
                        'payload' => ['token' => $p['photo_id']],
                    ];
                }
                $adminKeyboard = function_exists('getMaxAdminCardKeyboard')
                    ? getMaxAdminCardKeyboard($adId, $adInfo['chat_id'] ?? '', false, 1, 'paid')
                    : [];
                $adminMid = $db->getAdminCardMessageId($adId);
                if (!empty($adminMid)) {
                    $maxClient->editMessage($adminMid, $adminText, $adminKeyboard, $adminAttachments);
                } else {
                    $res = $maxClient->sendMessage($adminUserId, $adminText, $adminKeyboard, $adminAttachments);
                    if (!empty($res['data']['message']['body']['mid'])) {
                        $db->saveAdminCardMessageId($adId, $res['data']['message']['body']['mid']);
                    }
                }
            }

            $this->logPin("Автоподтверждена оплата MCP-закрепа для объявления #{$adId} (payment_id={$mcpPaymentId})");

            return [
                'status'            => 'succeeded',
                'paid'              => true,
                'already_processed' => false,
                'payment_id'        => $mcpPaymentId,
            ];
        }

        if ($tracePendingToAdmin && $traceToAdmin) {
            try {
                $verifyCard = $tracer->formatVerifyCard($adId, $mcpPaymentId, $httpCode, $durMs, $payStatus !== '' ? $payStatus : 'pending');
                $maxClient->sendMessage($adminUserId, $verifyCard);
            } catch (\Throwable $e) {
                $this->logPin("Ошибка отправки pending-трейса админу для #{$adId}: " . $e->getMessage());
            }
        }

        return [
            'status'            => $payStatus !== '' ? $payStatus : 'pending',
            'paid'              => false,
            'already_processed' => false,
            'payment_id'        => $mcpPaymentId,
        ];
    }

    /**
     * Мгновенный сброс активных и ожидающих закрепов (для админ-команды /unpin)
     *
     * @return array{reset_count: int, expired_count: int, cancelled_count: int, pinned_message_ids: array<int, string>, unpin_res: ?array}
     */
    public function resetPinSlot(MaxApiClient $maxClient, Db $db): array {
        $channelChatId = defined('MAX_CHANNEL_CHAT_ID') ? MAX_CHANNEL_CHAT_ID : 0;
        $stats = $db->resetAllActiveAndPendingPins();

        $unpinRes = null;
        if (!empty($stats['pinned_message_ids']) || ($stats['expired_count'] ?? 0) > 0) {
            try {
                $unpinRes = $maxClient->unpinMessage($channelChatId);
                if (empty($unpinRes['success'])) {
                    $this->logPin("Предупреждение при unpinMessage в канале {$channelChatId}: " . json_encode($unpinRes, JSON_UNESCAPED_UNICODE));
                }
            } catch (\Throwable $e) {
                $this->logPin("Исключение при unpinMessage в канале {$channelChatId}: " . $e->getMessage());
            }
        }

        $this->logPin("Админ-сброс слота закрепа (/unpin): сброшено записей = " . ($stats['reset_count'] ?? 0));

        return array_merge($stats, ['unpin_res' => $unpinRes]);
    }

    /**
     * Логирование событий закрепов в logs/pins.log
     */
    private function logPin(string $message): void {
        $logDir = defined('LOG_DIR') ? LOG_DIR : __DIR__ . '/../logs/';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0777, true);
        }
        $logFile = $logDir . 'pins.log';
        $time = date('Y-m-d H:i:s');
        @file_put_contents($logFile, "[{$time}] {$message}\n", FILE_APPEND);
    }
}
