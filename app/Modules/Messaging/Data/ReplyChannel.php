<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\ChannelKind;

/**
 * Чи може майстер відповісти в розмові цим каналом (задача 2.1.3, арх. 9.2: відповідь — лише каналом розмови, без
 * фолбеку; SMS — лише явним вибором майстра). $reason — чому ні: not_connected (каналу немає: драйвера чи SMS — 2.2.1),
 * account_unavailable (бота відключено або токен недійсний), або причина драйвера (bot_blocked, not_started…).
 */
final readonly class ReplyChannel
{
    public const string REASON_NOT_CONNECTED = 'not_connected';

    public const string REASON_ACCOUNT_UNAVAILABLE = 'account_unavailable';

    public function __construct(
        public ChannelKind $channel,
        public bool $available,
        public ?string $reason,
    ) {}
}
