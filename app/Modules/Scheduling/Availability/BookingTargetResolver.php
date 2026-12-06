<?php

namespace App\Modules\Scheduling\Availability;

use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Data\BookingTarget;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\SelectionField;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Support\EffectiveRules;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Enums\TenantMode;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Container\Attributes\Scoped;

/**
 * Перевірка вибору послуг і майстра (контракт BookingTargets, арх. 6.1, 6.4): та сама для вікон сторінки запису,
 * публічного запису й API майстра, тож календар не показує вікон на вибір, який запис відхилить.
 */
#[Scoped]
final readonly class BookingTargetResolver implements BookingTargets
{
    public function __construct(
        private TenantContext $context,
        private TenantDirectory $tenants,
        private SelectionCatalog $catalog,
        private EffectiveRules $rules,
    ) {}

    public function resolve(Audience $audience, string $serviceId, array $addonIds, ?string $staffId, string $from, string $to): BookingTarget
    {
        $isClient = $audience === Audience::Client;
        $selection = $this->catalog->load($audience, $serviceId, $addonIds);
        if ($staffId !== null) {
            $staff = $this->tenants->staffMember($staffId);

            if ($staff === null || ! $staff->isActive || ($isClient && ! $staff->isBookable)) {
                throw new InvalidSelection(SelectionField::Staff, __($isClient ? 'booking.staff_unavailable' : 'booking.staff_inactive'));
            }

            return $this->target($selection, $staff, [$staff->id], 'booking.staff_does_not_perform');
        }

        $staff = array_values(array_filter(
            $this->tenants->activeStaff(),
            static fn (StaffMember $member): bool => ! $isClient || $member->isBookable,
        ));

        // Соло (чи студія з одним майстром онлайн): майстра не треба обирати.
        if ($isClient && count($staff) === 1) {
            return $this->target($selection, $staff[0], [$staff[0]->id], 'booking.staff_does_not_perform');
        }

        if ($isClient && ($staff === [] || ! $this->anyStaffAllowed($from, $to))) {
            throw new InvalidSelection(SelectionField::Staff, __('booking.staff_required'));
        }

        return $this->target($selection, null, array_map(static fn (StaffMember $member): string => $member->id, $staff), 'booking.nobody_performs');
    }

    /**
     * Ціль із майстрами $staffIds, що виконують увесь вибір; жоден не виконує — InvalidSelection з $message.
     *
     * @param  list<string>  $staffIds
     *
     * @throws InvalidSelection
     */
    private function target(Selection $selection, ?StaffMember $staff, array $staffIds, string $message): BookingTarget
    {
        $performers = $staffIds === [] ? [] : $this->catalog->performedBy($selection, $staffIds);

        if ($performers === []) {
            throw new InvalidSelection(SelectionField::Staff, __($message));
        }

        return new BookingTarget($selection->main, $selection->addons, $staff, $performers);
    }

    /**
     * «Будь-який вільний» для клієнта (арх. 6.4): лише в режимі studio і якщо allow_any_staff діє хоча б на одну
     * дату періоду (дефолт або період правил).
     */
    private function anyStaffAllowed(string $from, string $to): bool
    {
        $profile = $this->tenants->profile($this->context->requireTenantId());

        if ($profile === null || $profile->mode !== TenantMode::Studio) {
            return false;
        }

        $timeline = $this->rules->timeline($from, $to);

        if ($timeline === null) {
            return false;
        }

        foreach (EffectiveSchedule::dates($from, $to) as $date) {
            if ($timeline->for($date)->allowAnyStaff) {
                return true;
            }
        }

        return false;
    }
}
