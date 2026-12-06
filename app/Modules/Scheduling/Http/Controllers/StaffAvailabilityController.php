<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Scheduling\Availability\AvailabilityCache;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\StaffAvailability;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Http\Requests\StaffAvailabilityRequest;
use App\Modules\Scheduling\Http\Resources\StaffAvailabilityResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/availability (арх. 7.4, 6.1–6.4): вільні вікна для майстра (аудиторія STAFF).
 */
#[Group('Availability')]
final class StaffAvailabilityController
{
    /**
     * Вільні вікна.
     *
     * Для створення чи перенесення запису майстром: кожна дата періоду `from`–`to` (до 42 днів) з усіма вікнами, у які
     * вміщується вибір (послуга чи комбо + додаткові) з буферами. Мінімальний час до запису, горизонт і ущільнення на
     * майстра не діють; `recommended` позначає вікна, які бачать і клієнти. `staff=any` — будь-який майстер, що виконує
     * вибір (лише власник); без `staff` — сам учасник. Майстер студії бачить лише свої вікна.
     */
    public function __invoke(
        StaffAvailabilityRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        BookingTargets $targets,
        AvailabilityCache $cache,
    ): StaffAvailabilityResource {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
        $range = $request->dateRange();
        [$from, $to] = [$range->from->toDateString(), $range->to->toDateString()];

        $staffId = match (true) {
            $request->wantsAnyStaff() => (new SchedulePolicy)->viewAllStaff($member) ? null : throw new AccessDeniedHttpException,
            $request->staffId() !== null => (new SchedulePolicy)->view($member, (string) $request->staffId()) ? $request->staffId() : throw new AccessDeniedHttpException,
            default => $member->staffId,
        };

        try {
            $target = $targets->resolve(Audience::Staff, $request->serviceId(), $request->addonIds(), $staffId, $from, $to);
        } catch (InvalidSelection $e) {
            throw ValidationException::withMessages([$e->field->value => $e->getMessage()]);
        }

        $days = $cache->slots(new AvailabilityQuery(
            staffId: $target->staff?->id,
            serviceId: $target->service->id,
            from: $from,
            to: $to,
            audience: Audience::Staff,
            now: CarbonImmutable::now(),
            addonIds: $target->addonIds(),
        ));

        return new StaffAvailabilityResource(new StaffAvailability(
            serviceId: $target->service->id,
            addonIds: $target->addonIds(),
            staffId: $target->staff?->id,
            timezone: $tenant->timezone,
            currency: $tenant->currency,
            from: $from,
            to: $to,
            specs: $days[0]->specs ?? [],
            days: $days,
        ));
    }
}
