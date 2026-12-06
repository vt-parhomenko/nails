<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Data\TenantProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Профіль тенанта: GET і PATCH /api/v1/tenant (арх. 7.4). show_in_catalog, legal_name та інші службові поля
 * не віддаються.
 *
 * @property-read TenantProfile $resource
 */
final class TenantProfileResource extends JsonResource
{
    public function __construct(private readonly TenantProfile $profile)
    {
        parent::__construct($profile);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $contacts = $this->profile->contacts;

        return [
            'id' => $this->profile->id,
            /** Адреса сторінок: `example.ua/{slug}`. Змінює власник (`PATCH /tenant`); стара адреса веде на нову (301). */
            'slug' => $this->profile->slug,
            'name' => $this->profile->name,
            'mode' => $this->profile->mode,
            /** Часовий пояс IANA. */
            'timezone' => $this->profile->timezone,
            'currency' => $this->profile->currency,
            'city' => $this->profile->city,
            'address' => $this->profile->address,
            'address_precision' => $this->profile->addressPrecision,
            /** Широта; разом із `lng` або обидві `null`. */
            'lat' => self::coordinate($this->profile->lat),
            /** Довгота. */
            'lng' => self::coordinate($this->profile->lng),
            /** Публічні контакти; незаповнений — `null`. */
            'contacts' => [
                /** Телефон у форматі E.164. */
                'phone_public' => $contacts->phone,
                'instagram_username' => $contacts->instagramUsername,
                /** `viber://…` або `https://…`. */
                'viber_url' => $contacts->viberUrl,
            ],
            /** Версія для заголовка `If-Match` у `PATCH /tenant`. */
            'version' => $this->profile->version,
        ];
    }

    private static function coordinate(?string $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
