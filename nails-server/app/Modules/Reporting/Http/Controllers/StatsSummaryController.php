<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Reporting\Contracts\Statistics;
use App\Modules\Reporting\Http\Requests\StatsSummaryRequest;
use App\Modules\Reporting\Http\Resources\StatsSummaryResource;
use App\Modules\Reporting\Policies\StatsPolicy;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/v1/stats/summary (арх. 7.4, 10.4, задача 1.2.10).
 */
#[Group('Stats')]
final class StatsSummaryController
{
    /**
     * Статистика за період.
     *
     * Підсумок записів, що починаються в період `from`–`to` (включні дати в поясі тенанта, до 366 днів): записи за
     * статусами, скасування (ким), неявки, виручка за фактичними сумами виконаних записів і середній чек, топ послуг
     * виконаних записів, джерела записів (`source` і мітка посилання `referral_src`), нові й повторні клієнти.
     * Власник бачить статистику всієї студії або одного майстра (`staff`, зокрема вимкненого; невідомий — 422), майстер
     * студії — лише свою (чужий `staff` — 403).
     */
    public function __invoke(
        StatsSummaryRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        Statistics $statistics,
    ): StatsSummaryResource {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $policy = new StatsPolicy;
        $requested = $request->staffId();

        if ($requested !== null && ! $policy->view($member, $requested)) {
            throw new AccessDeniedHttpException;
        }

        if ($requested !== null && $tenants->staffMember($requested) === null) {
            throw ValidationException::withMessages(['staff' => __('reporting.staff_unknown')]);
        }

        $staffId = $requested ?? ($policy->viewAllStaff($member) ? null : $member->staffId);

        return new StatsSummaryResource(
            $statistics->summary($member->tenantId, $request->dateRange(), $staffId) ?? throw new NotFoundHttpException,
        );
    }
}
