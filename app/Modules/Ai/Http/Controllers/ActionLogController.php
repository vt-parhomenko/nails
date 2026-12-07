<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Http\Requests\ListActionLogRequest;
use App\Modules\Ai\Http\Resources\ActionLogEntryResource;
use App\Modules\Ai\Journal\ActionLogFeed;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Policies\ActionLogPolicy;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Журнал дій для застосунку майстра (GET /api/v1/action-log, арх. 7.4, 8.5.6, 8.18; задача 1.6.6). Маршрут — у
 * транзакції тенанта токена (tenant.token): RLS показує лише журнал цього тенанта; права в студії — ActionLogPolicy.
 */
#[Group('Action log')]
final class ActionLogController
{
    /**
     * Журнал дій.
     *
     * Що змінилося в кабінеті, від найновішого: хто (`actor`: ви, помічник, майстер, клієнтка, автоматично), коли й що
     * зроблено людськими словами (`title`, `details`), і план помічника, до якого належить рядок (`plan`), — з тим, чи
     * можна відкотити його зараз (`plan.undo.available`, кнопка «Відкотити» → `POST /agent/plans/{plan.id}/undo`) і чому
     * ні (`plan.undo.reason`, `plan.undo.message`). Власниця бачить усі дії студії, майстер студії — лише свої (сам чи
     * через помічника). Фільтри: `actor[]` (хто), `staff` (дії майстра; майстру студії — лише свій id, інакше 403;
     * невідомий — 422), `plan` (зміни одного плану; невідомий чи чужий — 422). Сторінки курсорні: наступна — з
     * `cursor = meta.next_cursor`, доки він не стане `null`. Телефонів, нотаток і стану до й після зміни тут немає.
     *
     * @throws ValidationException
     */
    public function __invoke(
        ListActionLogRequest $request,
        MemberDirectory $members,
        TenantDirectory $tenants,
        DatabaseManager $db,
        ActionLogFeed $feed,
    ): AnonymousResourceCollection {
        $member = $members->current() ?? throw new AccessDeniedHttpException;
        $policy = new ActionLogPolicy;
        $filter = $request->filter();
        $connection = $db->connection(TenantDb::CONNECTION);

        if ($filter->staffId !== null && ! $policy->viewStaff($member, $filter->staffId)) {
            throw new AccessDeniedHttpException;
        }

        if ($filter->staffId !== null && $tenants->staffMember($filter->staffId) === null) {
            throw ValidationException::withMessages(['staff' => __('action_log.errors.staff')]);
        }

        if ($filter->planId !== null) {
            $plan = PlanRows::findMany($connection, [$filter->planId])[$filter->planId] ?? null;

            if ($plan === null || ! $policy->viewPlan($member, $plan)) {
                throw ValidationException::withMessages(['plan' => __('action_log.errors.plan')]);
            }
        }

        $page = $feed->page($connection, $member, $filter, CarbonImmutable::now());

        return ActionLogEntryResource::collection($page);
    }
}
