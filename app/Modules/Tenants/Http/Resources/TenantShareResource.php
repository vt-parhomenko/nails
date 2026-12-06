<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Data\ShareLinks;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/tenant/share — посилання для «Поділитись» (арх. 7.4, 10.10). QR будує застосунок із qr_url.
 *
 * @property-read ShareLinks $resource
 */
final class TenantShareResource extends JsonResource
{
    public function __construct(private readonly ShareLinks $links)
    {
        parent::__construct($links);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Сторінка запису для надсилання посиланням (`src=link`). */
            'booking_url' => $this->links->bookingUrl,
            /** Те саме для QR-коду (`src=qr`). */
            'qr_url' => $this->links->qrUrl,
            /** Те саме для біо в Instagram (`src=ig`). */
            'instagram_bio_url' => $this->links->instagramBioUrl,
            /** Лендінг майстра. */
            'landing_url' => $this->links->landingUrl,
            /** Підпис під QR: «Онлайн-запис · {назва}». */
            'qr_caption' => $this->links->qrCaption,
            /** Telegram-бот майстра: `{url, username, has_main_web_app, status}`. До підключення бота (етап 2) — завжди `null`. */
            'telegram' => null,
            /** Профіль в Instagram або `null`, якщо не заповнено. */
            'instagram' => $this->links->instagramUsername === null ? null : [
                'url' => (string) $this->links->instagramUrl,
                'username' => (string) $this->links->instagramUsername,
            ],
            /** Viber або `null`, якщо не заповнено. */
            'viber' => $this->links->viberUrl === null ? null : [
                /** `viber://…` або `https://…`. */
                'url' => (string) $this->links->viberUrl,
            ],
        ];
    }
}
