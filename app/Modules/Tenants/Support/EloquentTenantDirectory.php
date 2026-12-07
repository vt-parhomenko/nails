<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Booking\Enums\ReferralSource;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\PublicContacts;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\TenantStatus;
use App\Modules\Tenants\Models\Staff;
use App\Modules\Tenants\Models\Tenant;

final class EloquentTenantDirectory implements TenantDirectory
{
    public function timezone(string $tenantId): ?string
    {
        $timezone = Tenant::query()->whereKey($tenantId)->value('timezone');

        return is_string($timezone) ? $timezone : null;
    }

    public function bookingUrl(string $tenantId): ?string
    {
        $slug = Tenant::query()->whereKey($tenantId)->value('slug');

        return is_string($slug) ? TenantLinks::booking($slug, ReferralSource::Link) : null;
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
            legalName: $tenant->legal_name,
            contacts: PublicContacts::fromArray($tenant->contacts),
            city: $tenant->city,
            address: $tenant->address,
            addressPrecision: $tenant->address_precision,
            lat: $tenant->lat,
            lng: $tenant->lng,
            version: $tenant->version,
        );
    }

    public function status(string $tenantId): ?TenantStatus
    {
        $status = Tenant::query()->whereKey($tenantId)->value('status');

        return $status instanceof TenantStatus ? $status : (is_string($status) ? TenantStatus::tryFrom($status) : null);
    }

    public function calendarVersion(string $tenantId): ?int
    {
        $version = Tenant::query()->whereKey($tenantId)->value('calendar_version');

        return $version === null ? null : (int) $version;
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

    public function staffForClientBooking(?string $staffId): ?StaffMember
    {
        if ($staffId !== null) {
            $staff = $this->staffMember($staffId);

            return $staff !== null && $staff->isActive && $staff->isBookable ? $staff : null;
        }

        $bookable = Staff::query()->where('is_active', true)->where('is_bookable', true)->limit(2)->get();

        return $bookable->count() === 1 ? self::member($bookable->firstOrFail()) : null;
    }

    private static function member(Staff $staff): StaffMember
    {
        return new StaffMember($staff->id, $staff->is_active, $staff->is_bookable, $staff->display_name);
    }
}
