<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\IdentityChannel;
use Carbon\CarbonImmutable;

/**
 * Хто написав у канал і що з цього випливає для ідентичності (ResolveChannelIdentity, арх. 4.5, 13.1): користувач
 * каналу (бот — channelAccountId, зовнішній id, профіль) і сигнали події — клієнт сам написав у чат (бот може йому
 * писати), натиснув Start, дав дозвіл писати, заблокував чи розблокував бота, повідомив телефон.
 *
 * profile — лише ім'я, прізвище, username і мова з профілю каналу (рядки); решта сирої події лишається в inbound_events.
 */
final readonly class InboundIdentity
{
    /**
     * @param  array<string, string>  $profile
     */
    public function __construct(
        public IdentityChannel $channel,
        public ?string $channelAccountId,
        public string $externalUserId,
        public array $profile,
        public CarbonImmutable $at,
        public bool $inbound = false,
        public bool $started = false,
        public bool $writeAccess = false,
        public bool $blocked = false,
        public bool $unblocked = false,
        public ?PhoneClaim $phone = null,
    ) {}
}
