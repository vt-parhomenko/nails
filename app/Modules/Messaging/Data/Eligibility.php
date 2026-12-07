<?php

namespace App\Modules\Messaging\Data;

/**
 * Чи можна написати ідентичності цим каналом зараз (ChannelDriver::eligibility(), арх. 9.1): так або ні з кодом причини
 * (not_started, bot_blocked, account_unavailable, outside_window, no_mobile…) — тоді outbox бере наступний канал.
 */
final readonly class Eligibility
{
    private function __construct(
        public bool $eligible,
        public ?string $reason,
    ) {}

    public static function yes(): self
    {
        return new self(true, null);
    }

    public static function no(string $reason): self
    {
        return new self(false, $reason);
    }
}
