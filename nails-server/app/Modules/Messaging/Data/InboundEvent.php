<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\InboundEventType;
use Carbon\CarbonImmutable;

/**
 * Розібрана вхідна подія каналу (ChannelDriver::parseInbound(), арх. 13.1): що сталося, від кого й коли.
 *
 * - Message — текст і/або вкладення (attachments: голосове {kind: voice, duration_s, file_id, mime}, фото тощо — без
 *   вмісту файлу); externalMessageId — дедуплікація в стрічці розмови.
 * - Contact — контакт (InboundContact). Start — /start з параметром deep link. Callback — дані callback-кнопки.
 * - WriteAccess, Blocked, Unblocked — змінюють лише ідентичність. Delivery — статус вихідного (TurboSMS, 2.2.2).
 */
final readonly class InboundEvent
{
    /**
     * @param  list<array<string, mixed>>  $attachments
     */
    public function __construct(
        public InboundEventType $type,
        public InboundSender $sender,
        public CarbonImmutable $occurredAt,
        public ?string $externalMessageId = null,
        public ?string $text = null,
        public array $attachments = [],
        public ?InboundContact $contact = null,
        public ?string $startParam = null,
        public ?string $callbackData = null,
    ) {}
}
