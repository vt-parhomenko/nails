<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\ChannelKind;

/**
 * Відповідь майстра в розмові (POST /conversations/{id}/messages, задача 2.1.3): текст, канал (null — канал розмови),
 * хто відповідає (майстер і користувач).
 */
final readonly class StaffReply
{
    public function __construct(
        public string $text,
        public ?ChannelKind $channel,
        public string $staffId,
        public string $userId,
    ) {}
}
