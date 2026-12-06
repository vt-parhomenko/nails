<?php

namespace App\Modules\Tenants\Data;

/**
 * Посилання для «Поділитись» (GET /tenant/share, арх. 7.4, 10.10). Незаповнений контакт — null; Telegram — null,
 * доки немає підключеного бота (channel_accounts, етап 2).
 */
final readonly class ShareLinks
{
    public function __construct(
        public string $bookingUrl,
        public string $qrUrl,
        public string $instagramBioUrl,
        public string $landingUrl,
        public string $qrCaption,
        public ?string $instagramUsername,
        public ?string $instagramUrl,
        public ?string $viberUrl,
    ) {}
}
