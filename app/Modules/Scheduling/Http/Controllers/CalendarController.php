<?php

namespace App\Modules\Scheduling\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Scheduling\Availability\StaffCalendar;
use App\Modules\Scheduling\Http\Requests\CalendarRequest;
use App\Modules\Scheduling\Http\Resources\CalendarResource;
use App\Modules\Scheduling\Policies\SchedulePolicy;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\StaffMember;
use Dedoc\Scramble\Attributes\Group;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/calendar (арх. 7.4, 10.7).
 */
#[Group('Calendar')]
final class CalendarController
{
    /**
     * Календар.
     *
     * Розгорнуті дні періоду `from`–`to` (до 42 днів): для кожного майстра — ефективні робочий час і перерви
     * (тижневий шаблон з винятками розкладу на ці дати) та записи, що починаються цього дня. Власник бачить усіх
     * активних майстрів (або одного — `staff`), майстер студії — лише себе.
     */
    public function __invoke(
        CalendarRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        StaffCalendar $calendar,
    ): CalendarResource {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $tenant = $tenants->profile($member->tenantId) ?? throw new NotFoundHttpException;
        $requested = $request->staffId();

        if ($requested !== null && ! (new SchedulePolicy)->view($member, $requested)) {
            throw new AccessDeniedHttpException;
        }

        $staffIds = match (true) {
            $requested !== null => $tenants->staffMember($requested) === null ? [] : [$requested],
            (new SchedulePolicy)->viewAllStaff($member) => array_map(static fn (StaffMember $s): string => $s->id, $tenants->activeStaff()),
            default => [$member->staffId],
        };

        return new CalendarResource($calendar->build($tenant, $request->dateRange(), $staffIds));
    }
}
