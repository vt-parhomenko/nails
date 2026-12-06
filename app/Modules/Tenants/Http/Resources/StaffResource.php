<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Data\StaffView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Майстер у API майстра (GET/PATCH /staff, арх. 4.2, 7.4).
 *
 * @property-read StaffView $resource
 */
final class StaffResource extends JsonResource
{
    public function __construct(private readonly StaffView $staff)
    {
        parent::__construct($staff);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->staff->id,
            'display_name' => $this->staff->displayName,
            'bio' => $this->staff->bio,
            /** Колір у календарі, `#rrggbb`, або `null`. */
            'color' => $this->staff->color,
            'position' => $this->staff->position,
            /** Приймає онлайн-запис від клієнтів. */
            'is_bookable' => $this->staff->isBookable,
            /** Працює в студії; неактивний не приймає записів і не входить у застосунок. */
            'is_active' => $this->staff->isActive,
            /** Має обліковий запис для входу в застосунок. */
            'has_account' => $this->staff->hasAccount,
            /** Версія для `If-Match` у `PATCH`. */
            'version' => $this->staff->version,
        ];
    }
}
