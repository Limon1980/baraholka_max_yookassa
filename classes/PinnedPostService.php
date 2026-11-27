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
