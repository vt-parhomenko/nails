<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Models\Staff;
use App\Modules\Tenants\Models\Tenant;

final class EloquentTenantDirectory implements TenantDirectory
{
    public function timezone(string $tenantId): ?string
    {
        $timezone = Tenant::query()->whereKey($tenantId)->value('timezone');

        return is_string($timezone) ? $timezone : null;
    }

    public function profile(string $tenantId): ?TenantProfile
    {
        $tenant = Tenant::query()->find($tenantId);

        return $tenant === null ? null : new TenantProfile(
            id: $tenant->id,
            slug: $tenant->slug,
            name: $tenant->name,
            mode: $tenant->mode,
            timezone: $tenant->timezone,
            currency: $tenant->currency,
            calendarVersion: $tenant->calendar_version,
        );
    }

    public function staffMember(string $staffId): ?StaffMember
    {
        $staff = Staff::query()->find($staffId);

        return $staff === null ? null : self::member($staff);
    }

    public function activeStaff(): array
    {
        return array_values(Staff::query()
            ->where('is_active', true)
            ->orderBy('position')
            ->orderBy('display_name')
            ->orderBy('id')
            ->get()
            ->map(fn (Staff $staff): StaffMember => self::member($staff))
            ->all());
    }

    private static function member(Staff $staff): StaffMember
    {
        return new StaffMember($staff->id, $staff->is_active, $staff->is_bookable, $staff->display_name);
    }
}
