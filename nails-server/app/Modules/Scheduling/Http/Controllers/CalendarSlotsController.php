<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Scheduling\Availability\StaffCalendarSlots;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Http\Requests\CalendarSlotsRequest;
use App\Modules\Scheduling\Http\Resources\CalendarSlotsResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/calendar/slots (сітка слотів дня, задача 1.4.13, арх. 7.24).
 */
#[Group('Calendar')]
final class CalendarSlotsController
{
    /**
     * Сітка слотів дня.
     *
     * Для сітки «Сьогодні» й дня з «Тижня» (разом з `GET /calendar`, де записи, робочий час і перерви): для кожного
     * майстра й кожної дати періоду `from`–`to` (до 7 днів) — крок сітки й усі вільні слоти, тобто моменти, з яких
     * вміщується еталонна послуга (як вікна `GET /availability`), і чи пропонує кожен із них сторінка запису саме
     * зараз (`offered`), а якщо ні — чому (`not_offered_reason`: `past`, `online_booking_off`, `beyond_horizon`,
     * `min_lead`, `compaction`). Відкриті слоти — рівно ті, що віддає публічний `availability/slots` для цього майстра
     * й цієї послуги. Еталонна послуга — `service` (і `addons[]`) з запиту або в кожного майстра найкоротша з
     * онлайн-записом. Власник бачить усіх активних майстрів (або одного — `staff`), майстер студії — лише себе.
     *
     * @throws ValidationException
     */
    public function __invoke(
        CalendarSlotsRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        StaffCalendarSlots $slots,
    ): CalendarSlotsResource {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
        $requested = $request->staffId();
        $policy = new SchedulePolicy;

        if ($requested !== null && ! $policy->view($member, $requested)) {
            throw new AccessDeniedHttpException;
        }

        $staff = match (true) {
            $requested !== null => self::listOf($tenants->staffMember($requested)),
            $policy->viewAllStaff($member) => $tenants->activeStaff(),
            default => self::listOf($tenants->staffMember($member->staffId)),
        };

        try {
            $grid = $slots->build($tenant, $request->dateRange(), $staff, $request->serviceId(), $request->addonIds(), CarbonImmutable::now());
        } catch (InvalidSelection $e) {
            // Поля запиту збігаються з частинами вибору: service, addons.
            throw ValidationException::withMessages([$e->field->value => $e->getMessage()]);
        }

        return new CalendarSlotsResource($grid);
    }

    /**
     * @return list<StaffMember>
     */
    private static function listOf(?StaffMember $staff): array
    {
        return $staff === null ? [] : [$staff];
    }
}
