<?php

namespace App\Modules\Messaging\Data;

/**
 * Користувач каналу, від якого подія (арх. 13.1): зовнішній id (user id Telegram) і профіль — лише first_name,
 * last_name, username, language_code (рядки).
 */
final readonly class InboundSender
{
    /**
     * @param  array<string, string>  $profile
     */
    public function __construct(
        public string $externalUserId,
        public array $profile = [],
    ) {}
}
