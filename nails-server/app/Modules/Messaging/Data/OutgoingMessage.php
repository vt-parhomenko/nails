<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\MessagePurpose;

/**
 * Повідомлення клієнту для ChannelDriver::send() (арх. 9.1, 13.1): ключ ідемпотентності (id рядка outbox; TurboSMS —
 * sequence_id), призначення, простий текст без розмітки й абстрактні кнопки.
 */
final readonly class OutgoingMessage
{
    /**
     * @param  list<MessageButton>  $buttons
     */
    public function __construct(
        public string $idempotencyKey,
        public MessagePurpose $purpose,
        public string $text,
        public array $buttons = [],
    ) {}
}
