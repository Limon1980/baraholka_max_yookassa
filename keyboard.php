<?php
/**
 * Генератор inline-клавиатур для мессенджера MAX
 * Формат спецификации: https://dev.max.ru/docs-api/use-cases/sending-messages/keyboard
 */

/**
 * Создание кнопки типа callback
 */
function maxButtonCallback(string $text, string $payload): array {
    return [
        'type'    => 'callback',
        'text'    => $text,
        'payload' => $payload,
    ];
}

/**
 * Создание кнопки типа link (ссылка)
 */
function maxButtonLink(string $text, string $url): array {
    return [
        'type' => 'link',
        'text' => $text,
        'url'  => $url,
    ];
}

/**
 * Создание кнопки типа request_contact (запрос контакта)
 */
function maxButtonContact(string $text = '📞 Поделиться контактом'): array {
    return [
        'type' => 'request_contact',
        'text' => $text,
    ];
}

/**
 * Главное стартовое меню бота (/start)
 */
function getMaxStartKeyboard(): array {
    return [
        [
            maxButtonCallback('📝 Подать объявление', 'btn_new_ad'),
        ],
        [
            maxButtonCallback('📋 Мои объявления', 'btn_my_ads'),
            maxButtonCallback('📖 Правила', 'btn_rules'),
        ],
    ];
}

/**
 * Меню с кнопкой возврата назад
 */
function getMaxBackKeyboard(): array {
    return [
        [
            maxButtonCallback('🔙 В главное меню', 'btn_cancel'),
        ],
    ];
}

/**
 * Клавиатура раздела «Правила» с кнопкой вызова контакта администратора
 */
function getMaxRulesKeyboard(): array {
    return [
        [
            maxButtonCallback('✍️ Написать админу', 'btn_contact_admin'),
        ],
        [
            maxButtonCallback('🔙 В главное меню', 'btn_cancel'),
        ],
    ];
}

/**
 * Меню черновика объявления (после ввода текста)
 */
function getMaxDraftMenuKeyboard(int $draftId = 0): array {
    return [
        [
            maxButtonCallback('🚀 Опубликовать', "publish_{$draftId}"),
            maxButtonCallback('👁 Предпросмотр', "preview_{$draftId}"),
        ],
        [
            maxButtonCallback('📷 Добавить фото', "add_photo_{$draftId}"),
            maxButtonCallback('❌ Удалить', "delete_{$draftId}"),
        ],
    ];
}

/**
 * Меню на этапе добавления фото
 */
function getMaxPhotoMenuKeyboard(int $draftId = 0): array {
    return [
        [
            maxButtonCallback('🚀 Опубликовать', "publish_{$draftId}"),
            maxButtonCallback('👁 Предпросмотр', "preview_{$draftId}"),
        ],
        [
            maxButtonCallback('❌ Удалить черновик', "delete_{$draftId}"),
        ],
    ];
}

/**
 * Меню при отсутствии контактов
 */
function getMaxNoContactKeyboard(int $draftId = 0): array {
    return [
        [
            maxButtonCallback('🔄 Начать заново', "delete_{$draftId}"),
        ],
    ];
}

/**
 * Меню при отсутствии фото ("Только текст" или "Добавить фото")
 */
function getMaxNoPhotoKeyboard(int $draftId = 0): array {
    return [
        [
            maxButtonCallback('📄 Только текст', "text_only_{$draftId}"),
            maxButtonCallback('📷 Добавить фото', "add_photo_{$draftId}"),
        ],
        [
            maxButtonCallback('❌ Отмена', "cancel_{$draftId}"),
        ],
    ];
}

/**
 * Меню отмены текущего действия
 */
function getMaxCancelKeyboard(string $action = 'cancel'): array {
    return [
        [
            maxButtonCallback('🔙 Назад / Отмена', $action),
        ],
    ];
}

/**
 * Админ-клавиатура для модерации объявления
 */
function getMaxAdminModerationKeyboard(int $adId): array {
    return [
        [
            maxButtonCallback('✅ Одобрить', "admin_approve_{$adId}"),
            maxButtonCallback('🚫 Отклонить', "admin_reject_{$adId}"),
        ],
    ];
}

/**
 * Интерактивная карточка модератора: статус "На модерации"
 */
function getMaxAdminCardKeyboard(int $adId, string|int $userId = '', bool $hasAiError = false, int $payStatus = 0, string $pinStatus = 'none'): array {
    $replyPayload = !empty($userId) ? "cmd_reply_user_{$userId}" : "cmd_reply_ad_{$adId}";
    $price = defined('AD_COMMERCIAL_PRICE') ? (int)AD_COMMERCIAL_PRICE : 50;

    // Специальная карточка для оплаченного закрепа объявления
    if ($pinStatus === 'paid') {
        $buttons = [
            [
                maxButtonCallback('📌 Опубликовать и закрепить', "cmd_pin_publish_{$adId}"),
            ],
            [
                maxButtonCallback('💬 Написать автору', $replyPayload),
                maxButtonCallback('🗑 Удалить', "cmd_delete_{$adId}"),
            ],
            [
                maxButtonCallback('✏️ Редактировать', "cmd_edit_{$adId}"),
            ],
        ];
        if ($hasAiError) {
            $buttons[] = [
                maxButtonCallback('🔄 Повторить проверку ИИ', "cmd_ai_retry_{$adId}"),
            ];
        }
        return $buttons;
    }

    if ($payStatus !== 1) {
        $buttons = [
            [
                maxButtonCallback('🚀 Опубликовать', "cmd_post_{$adId}"),
                maxButtonCallback('📥 В очередь', "cmd_addlist_{$adId}"),
            ],
            [
                maxButtonCallback("💳 Платное (СБП {$price} ₽)", "cmd_pay_{$adId}"),
                maxButtonCallback('✏️ Редактировать', "cmd_edit_{$adId}"),
            ],
            [
                maxButtonCallback('💬 Написать автору', $replyPayload),
                maxButtonCallback('🗑 Удалить', "cmd_delete_{$adId}"),
            ],
            [
                maxButtonCallback('📦 Добавить все в очередь', 'cmd_addlistall'),
            ],
        ];
    } else {
        $buttons = [
            [
                maxButtonCallback('🚀 Опубликовать', "cmd_post_{$adId}"),
                maxButtonCallback('📥 В очередь', "cmd_addlist_{$adId}"),
            ],
            [
                maxButtonCallback('✏️ Редактировать', "cmd_edit_{$adId}"),
                maxButtonCallback('🗑 Удалить', "cmd_delete_{$adId}"),
            ],
            [
                maxButtonCallback('💬 Написать автору', $replyPayload),
                maxButtonCallback('📦 Добавить все в очередь', 'cmd_addlistall'),
            ],
        ];
    }

    if ($hasAiError) {
        $buttons[] = [
            maxButtonCallback('🔄 Повторить проверку ИИ', "cmd_ai_retry_{$adId}"),
        ];
    }

    return $buttons;
}

/**
 * Клавиатура администратора в режиме ввода сообщения пользователю / активного чата
 */
function getMaxAdminChatKeyboard(string|int $userId): array {
    return [
        [
            maxButtonCallback('⏹ Завершить диалог', "cmd_stopchat_{$userId}"),
        ],
    ];
}

/**
 * Клавиатура администратора после получения ответа от пользователя
 */
function getMaxAdminChatAfterReplyKeyboard(string|int $userId): array {
    return [
        [
            maxButtonCallback('✉️ Написать еще', "cmd_reply_user_{$userId}"),
            maxButtonCallback('⏹ Завершить диалог', "cmd_stopchat_{$userId}"),
        ],
    ];
}

/**
 * Клавиатура пользователя в режиме диалога с администратором
 */
function getMaxUserChatKeyboard(): array {
    return [
        [
            maxButtonCallback('❌ Завершить диалог', 'cmd_user_stopchat'),
        ],
    ];
}

/**
 * Интерактивная карточка модератора: статус "В очереди"
 */
function getMaxAdminQueueCardKeyboard(int $adId): array {
    return [
        [
            maxButtonCallback('🚀 Опубликовать сейчас', "cmd_post_{$adId}"),
            maxButtonCallback('❌ Убрать из очереди', "cmd_deletelist_{$adId}"),
        ],
        [
            maxButtonCallback('✏️ Редактировать', "cmd_edit_{$adId}"),
            maxButtonCallback('🗑 Удалить', "cmd_delete_{$adId}"),
        ],
    ];
}

/**
 * Карточка после публикации или удаления (ссылка на канал или пустая)
 */
function getMaxAdminFinishedCardKeyboard(?string $channelName = null): array {
    if (empty($channelName)) {
        $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
    }
    if (!empty($channelName)) {
        return [
            [
                maxButtonLink('📢 Посмотреть в канале', "https://max.ru/{$channelName}"),
            ],
        ];
    }
    return [];
}

/**
 * Клавиатура отмены мастера рассылки на шаге 1 (ввод текста)
 */
function getMaxBroadcastCancelKeyboard(): array {
    return [
        [
            maxButtonCallback('❌ Отменить рассылку', 'btn_bc_cancel'),
        ],
    ];
}

/**
 * Клавиатура мастера рассылки на шаге 2 (выбор медиа: фото/видео или пропуск)
 */
function getMaxBroadcastMediaKeyboard(int $broadcastId): array {
    return [
        [
            maxButtonCallback('⏭ Без медиа (/skip)', "btn_bc_skip_{$broadcastId}"),
            maxButtonCallback('❌ Отменить рассылку', "btn_bc_cancel_{$broadcastId}"),
        ],
    ];
}

/**
 * Клавиатура мастера рассылки на шаге 3 (предпросмотр и запуск)
 */
function getMaxBroadcastReadyKeyboard(int $broadcastId): array {
    return [
        [
            maxButtonCallback('🚀 Запустить рассылку', "btn_bc_start_{$broadcastId}"),
            maxButtonCallback('❌ Отменить', "btn_bc_cancel_{$broadcastId}"),
        ],
    ];
}

/**
 * Клавиатура оплаты коммерческого объявления через ЮKassa
 */
function getMaxPaymentKeyboard(string $payUrl, int $adId): array {
    $price = defined('AD_COMMERCIAL_PRICE') ? (int)AD_COMMERCIAL_PRICE : 50;
    return [
        [
            maxButtonLink("💳 Оплатить {$price} ₽ (СБП)", $payUrl),
        ],
        [
            maxButtonCallback('🔄 Я оплатил (проверить)', "check_pay_{$adId}"),
        ],
        [
            maxButtonCallback('❌ Отменить объявление', "cancel_ad_{$adId}"),
        ],
    ];
}

/**
 * Клавиатура карточки автомодерации комментариев для администратора
 */
function getMaxCommentModerationKeyboard(string $chatId, ?string $userNick, string $userId, ?string $channelUrl = null): array {
    $rows = [];

    // 1. Ссылка на канал
    $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : 'your_channel_name';
    $targetUrl = !empty($channelUrl) ? $channelUrl : "https://max.ru/{$channelName}";

    $rows[] = [
        maxButtonLink("📢 Открыть канал @{$channelName}", $targetUrl),
    ];

    $actionRow = [];

    // 2. Ссылка на профиль автора (если есть никнейм)
    $cleanNick = ltrim(trim((string)$userNick), '@');
    if (!empty($cleanNick)) {
        $actionRow[] = maxButtonLink('👤 Профиль автора', "https://max.ru/{$cleanNick}");
    }

    // 3. Кнопка вызова инкогнито-диалога с нарушителем (если известен user_id)
    if (!empty($userId) && $userId !== '0' && $userId !== 'unknown') {
        $actionRow[] = maxButtonCallback('⚠️ Написать нарушителю', "cmd_reply_user_{$userId}");
    }

    if (!empty($actionRow)) {
        $rows[] = $actionRow;
    }

    return $rows;
}

/**
 * Клавиатура выбора тарифа платного закрепления в канале
 *
 * @param int $adId ID объявления
 * @param array $tariffs Сетка тарифов (часы => ['hours' => N, 'price' => M, 'label' => '...'])
 * @return array
 */
function getMaxPinChoiceKeyboard(int $adId, array $tariffs): array {
    $buttons = [
        [
            maxButtonCallback('🆓 Опубликовать бесплатно (в ленту)', "pin_select_free_{$adId}"),
        ],
    ];

    foreach ($tariffs as $hours => $t) {
        $priceFormatted = number_format($t['price'], 0, '.', ' ');
        $buttons[] = [
            maxButtonCallback("📌 Закрепить на {$t['label']} ({$priceFormatted} ₽)", "pin_select_{$adId}_{$hours}"),
        ];
    }

    return $buttons;
}

/**
 * Клавиатура оплаты закрепления объявления через ЮKassa
 *
 * @param string $payUrl Ссылка на страницу оплаты ЮKassa
 * @param int $adId ID объявления
 * @param float|null $price Сумма к оплате (для красивой надписи на кнопке)
 * @return array
 */
function getMaxPinPaymentKeyboard(string $payUrl, int $adId, ?float $price = null): array {
    $isForceSbp = (!defined('YOOKASSA_TEST_MODE') || YOOKASSA_TEST_MODE !== true)
        && defined('YOOKASSA_FORCE_SBP') && YOOKASSA_FORCE_SBP === true;
    $methodSuffix = $isForceSbp ? ' (СБП)' : '';

    $btnTitle = $price !== null && $price > 0
        ? "💳 Оплатить " . number_format($price, 0, '.', ' ') . " ₽{$methodSuffix}"
        : "💳 Оплатить закреп{$methodSuffix}";

    return [
        [
            maxButtonLink($btnTitle, $payUrl),
        ],
        [
            maxButtonCallback('🔄 Я оплатил (проверить)', "check_pin_pay_{$adId}"),
        ],
        [
            maxButtonCallback('❌ Отказаться от закрепа', "cancel_pin_{$adId}"),
        ],
    ];
}

/**
 * Клавиатура админа для закрепленного сообщения
 */
function getMaxAdminPinnedCardKeyboard(?string $channelName = null): array {
    if (empty($channelName)) {
        $channelName = defined('MAX_CHANNEL_NAME') ? ltrim(MAX_CHANNEL_NAME, '@') : '';
    }
    if (!empty($channelName)) {
        return [
            [
                maxButtonLink('📌 Посмотреть закреп в канале', "https://max.ru/{$channelName}"),
            ],
        ];
    }
    return [];
}



