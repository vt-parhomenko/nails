<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\BookingPage;
use App\Modules\Booking\Data\StaffOffer;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Modules\Clients\Contracts\ConsentTexts;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Tenants\Contracts\LandingDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use Illuminate\Container\Attributes\Scoped;

/**
 * Збирає дані сторінки запису з контрактів модулів (арх. 3.2, правило 2) у транзакції тенанта запиту (tenant.slug).
 *
 * Хто що виконує (задача 1.3.2, арх. 6.4, 11.6) — за ServiceDirectory::forStaffMembers(), як у рушії вікон
 * (SelectionCatalog::performedBy()): майстер виконує послугу, якщо вона не вимкнена в staff_services, а комбо — якщо
 * виконує ще й кожну складову. Послуга, якої не виконує жоден майстер з онлайн-записом, на сторінку не потрапляє:
 * запит вікон на неї однаково дав би 422.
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

        $staff = array_values(array_filter(
            $this->tenants->activeStaff(),
            static fn (StaffMember $staff): bool => $staff->isBookable,
        ));
        $services = $this->services->bookableByClients();
        $addons = $this->services->addonsBookableByClients();
        $offers = $this->offers($staff, $services, $addons);

        // Лише те, що хтось виконує: послуги, майстри з хоча б однією послугою, додаткові до показаних послуг.
        $offered = [];

        foreach ($offers as $own) {
            foreach ($own as $offer) {
                $offered[$offer->serviceId] = true;
            }
        }

        $services = array_values(array_filter($services, static fn (ServiceDetails $s): bool => isset($offered[$s->id])));
        $bookableIds = array_map(static fn (ServiceDetails $s): string => $s->id, $services);
        $staff = array_values(array_filter($staff, static function (StaffMember $member) use ($offers, $bookableIds): bool {
            foreach ($offers[$member->id] ?? [] as $offer) {
                if (in_array($offer->serviceId, $bookableIds, true)) {
                    return true;
                }
            }

            return false;
        }));
        $addonIds = $this->addonIds($bookableIds, $addons, $offered);
        $linked = array_fill_keys(array_merge([], ...array_values($addonIds)), true);
        // На сторінці — лише показані послуги й додаткові до них.
        $shown = array_fill_keys($bookableIds, true) + $linked;
        $offers = array_map(
            static fn (array $own): array => array_values(array_filter($own, static fn (StaffOffer $offer): bool => isset($shown[$offer->serviceId]))),
            array_intersect_key($offers, array_flip(array_map(static fn (StaffMember $s): string => $s->id, $staff))),
        );

        return new BookingPage(
            tenant: $profile,
            services: $services,
            staff: $staff,
            window: $this->rules->clientWindow(),
            consent: $this->consents->currentForBooking($tenantId),
            accent: $this->landing->accent($tenantId),
            addons: array_values(array_filter($addons, static fn (ServiceDetails $addon): bool => isset($linked[$addon->id]))),
            addonIds: $addonIds,
            offers: $offers,
        );
    }

    /**
     * Що виконує кожен майстер і за якою ціною (перевизначення staff_services); для комбо — ще й сума цін складових.
     *
     * @param  list<StaffMember>  $staff
     * @param  list<ServiceDetails>  $services
     * @param  list<ServiceDetails>  $addons
     * @return array<string, list<StaffOffer>>
     */
    private function offers(array $staff, array $services, array $addons): array
    {
        if ($staff === [] || $services === []) {
            return [];
        }

        $comboIds = array_values(array_map(
            static fn (ServiceDetails $s): string => $s->id,
            array_filter($services, static fn (ServiceDetails $s): bool => $s->kind === ServiceKind::Combo),
        ));
        $comboItems = $this->services->comboItemIdsForMany($comboIds);
        $offerable = [...$services, ...$addons];
        $ids = array_values(array_unique([
            ...array_map(static fn (ServiceDetails $s): string => $s->id, $offerable),
            ...array_merge([], ...array_values($comboItems)),
        ]));
        $byStaff = $this->services->forStaffMembers($ids, array_map(static fn (StaffMember $s): string => $s->id, $staff));
        $offers = [];

        foreach ($staff as $member) {
            $own = $byStaff[$member->id] ?? [];
            $offers[$member->id] = [];

            foreach ($offerable as $service) {
                $details = $own[$service->id] ?? null;

                if ($details === null) {
                    continue;
                }

                $regular = null;

                if ($service->kind === ServiceKind::Combo) {
                    $regular = 0;

                    foreach ($comboItems[$service->id] ?? [] as $itemId) {
                        if (! isset($own[$itemId])) {
                            // Складової майстер не виконує — комбо теж (як у рушії вікон).
                            continue 2;
                        }

                        $regular += $own[$itemId]->priceAmount;
                    }
                }

                $offers[$member->id][] = new StaffOffer($service->id, $details->durationMin, $details->priceAmount, $regular);
            }
        }

        return $offers;
    }

    /**
     * Додаткові кожної послуги, які клієнт може обрати сам і які хтось виконує (порядок service_addons).
     *
     * @param  list<string>  $serviceIds
     * @param  list<ServiceDetails>  $addons
     * @param  array<string, true>  $offered
     * @return array<string, list<string>>
     */
    private function addonIds(array $serviceIds, array $addons, array $offered): array
    {
        $online = array_fill_keys(array_map(static fn (ServiceDetails $addon): string => $addon->id, $addons), true);

        return array_map(
            static fn (array $ids): array => array_values(array_filter($ids, static fn (string $id): bool => isset($online[$id], $offered[$id]))),
            $this->services->addonIdsForMany($serviceIds),
        );
    }
}
