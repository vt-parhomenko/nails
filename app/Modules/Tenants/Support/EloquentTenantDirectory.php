<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Models\Staff;
use App\Modules\Tenants\Models\Tenant;

final class EloquentTenantDirectory implements TenantDirectory
{
    public function timezone(string $tenantId): ?string
    {
        $timezone = Tenant::query()->whereKey($tenantId)->value('timezone');

        return is_string($timezone) ? $timezone : null;
    }

    public function staffMember(string $staffId): ?StaffMember
    {
        $staff = Staff::query()->find($staffId);

        return $staff === null ? null : new StaffMember($staff->id, $staff->is_active, $staff->is_bookable);
    }
}
