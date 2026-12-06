<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Identity\Data\Me;
use App\Modules\Tenants\Data\StaffMember;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/me (арх. 7.4, 10.8). show_in_catalog та інші службові поля тенанта не віддаються.
 *
 * @property-read Me $resource
 */
final class MeResource extends JsonResource
{
    public function __construct(private readonly Me $me)
    {
        parent::__construct($me);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user' => [
                'id' => $this->me->userId,
                'name' => $this->me->userName,
                /** Телефон у форматі E.164. */
                'phone' => $this->me->phoneE164,
            ],
            'tenant' => [
                'id' => $this->me->tenant->id,
                'name' => $this->me->tenant->name,
                'slug' => $this->me->tenant->slug,
                'mode' => $this->me->tenant->mode,
                /** Часовий пояс IANA: у ньому «сьогодні» і час у відповідях API. */
                'timezone' => $this->me->tenant->timezone,
                'currency' => $this->me->tenant->currency,
            ],
            'role' => $this->me->role,
            /** Запис staff поточного користувача в цьому тенанті. */
            'staff_id' => $this->me->staffId,
            /** Майстри, чиї записи й розклад видно користувачу: власнику — усі активні, майстру — лише свій. */
            'staff' => collect($this->me->staff)->map(static fn (StaffMember $staff): array => [
                'id' => $staff->id,
                'display_name' => $staff->displayName,
            ])->values()->all(),
        ];
    }
}
