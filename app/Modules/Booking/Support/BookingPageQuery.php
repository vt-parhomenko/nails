<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\BookingPage;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Tenants\Contracts\LandingDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use Illuminate\Container\Attributes\Scoped;

/**
 * Збирає дані сторінки запису з контрактів модулів (арх. 3.2, правило 2) у транзакції тенанта запиту (tenant.slug).
 */
#[Scoped]
final readonly class BookingPageQuery
{
    public function __construct(
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
        private BookingRules $rules,
        private ConsentTexts $consents,
        private LandingDirectory $landing,
    ) {}

    /**
     * null — тенанта не видно (не мало б статися після tenant.slug).
     */
    public function forTenant(string $tenantId): ?BookingPage
    {
        $profile = $this->tenants->profile($tenantId);

        if ($profile === null) {
            return null;
        }

        return new BookingPage(
            tenant: $profile,
            services: $this->services->bookableByClients(),
            staff: array_values(array_filter(
                $this->tenants->activeStaff(),
                static fn (StaffMember $staff): bool => $staff->isBookable,
            )),
            window: $this->rules->clientWindow(),
            consent: $this->consents->currentForBooking($tenantId),
            accent: $this->landing->accent($tenantId),
        );
    }
}
