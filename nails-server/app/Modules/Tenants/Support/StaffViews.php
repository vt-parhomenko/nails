<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Data\StaffView;
use App\Modules\Tenants\Models\Staff;

/**
 * Читання персоналу для API майстра (арх. 4.2, 5.6, 7.4) у транзакції тенанта запиту: живі (не видалені) майстри
 * в порядку position, потім імені. Власник бачить усіх (зокрема неактивних — ними він керує), майстер студії — себе.
 */
final class StaffViews
{
    /**
     * @return list<StaffView>
     */
    public function visibleTo(Member $member): array
    {
        $scope = $member->staffScope();

        return array_values(Staff::query()
            ->when($scope !== null, fn ($query) => $query->whereKey($scope))
            ->orderBy('position')
            ->orderBy('display_name')
            ->orderBy('id')
            ->get()
            ->map(self::view(...))
            ->all());
    }

    public function find(string $staffId): ?StaffView
    {
        $staff = Staff::query()->find($staffId);

        return $staff === null ? null : self::view($staff);
    }

    public static function view(Staff $staff): StaffView
    {
        return new StaffView(
            id: $staff->id,
            displayName: $staff->display_name,
            bio: $staff->bio,
            color: $staff->color,
            position: $staff->position,
            isBookable: $staff->is_bookable,
            isActive: $staff->is_active,
            hasAccount: $staff->user_id !== null,
            version: $staff->version,
        );
    }
}
