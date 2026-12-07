<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Actions\ConfirmPlan;
use App\Modules\Ai\Actions\RejectPlan;
use App\Modules\Ai\Actions\UndoPlan;
use App\Modules\Ai\Actions\UpdatePlanItem;
use App\Modules\Ai\Enums\PlanConfirmedVia;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\PlanNotOpen;
use App\Modules\Ai\Exceptions\UndoRejected;
use App\Modules\Ai\Http\Problems\PlanExpired;
use App\Modules\Ai\Http\Problems\PlanStale;
use App\Modules\Ai\Http\Problems\UndoConflict;
use App\Modules\Ai\Http\Requests\ConfirmPlanRequest;
use App\Modules\Ai\Http\Requests\UpdatePlanItemRequest;
use App\Modules\Ai\Http\Resources\AgentPlanResource;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Identity\Data\Member;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Closure;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Плани дій агента майстра (арх. 7.4, 8.5.4, 8.5.6; задача 1.5.6): картка, правки, підтвердження, відхилення й відкат.
 * Усе — у транзакції запиту (tenant.token); план бачить і змінює лише той, хто його отримав (чужий — 404, як хід).
 * Жодна зміна записів, розкладу чи клієнтів не відбувається без confirm (чи undo, який є явною дією майстра).
 */
#[Group('Agent')]
final class AgentPlanController
{
    /**
     * План дій.
     *
     * Стан і картка плану — для відновлення після перепідключення чи повернення з фону.
     *
     * @throws NotFoundHttpException
     */
    public function show(string $plan, MemberDirectory $members, TenantDb $db, Plans $plans): AgentPlanResource
    {
        $member = $this->member($members);
        $now = CarbonImmutable::now();

        return $db->run($member->tenantId, function (Connection $connection) use ($member, $plan, $plans, $now): AgentPlanResource {
            $found = PlanRows::findForUser($connection, $plan, $member->userId) ?? throw new NotFoundHttpException;

            return $this->resource($found, $plans, $member, $connection, $now);
        });
    }

    /**
     * Правка пункту картки.
     *
     * Рівно одна з `select` (обрати клієнтку `client` чи інший час `start`), `toggle` (`enabled`, `notify_client`),
     * `edit` (`text`, `sms_text` розсилки; `work`, `breaks` дня), `exclude` (`recipient` розсилки). Версія плану — в
     * `If-Match`. Сервер ще раз перевіряє весь план і повертає нову версію картки (і `plan.updated`). Застаріла версія —
     * 409 `plan_stale` зі свіжою карткою, прострочений план — 409 `plan_expired`.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     * @throws PlanStale
     * @throws PlanExpired
     */
    public function updateItem(string $plan, int $seq, UpdatePlanItemRequest $request, MemberDirectory $members, TenantDb $db, Plans $plans, UpdatePlanItem $update): AgentPlanResource
    {
        $member = $this->member($members);
        [$operation, $key, $value] = $request->change();
        $version = RequireIfMatch::version($request);
        $now = CarbonImmutable::now();

        return $this->guard(fn (): AgentPlanResource => $db->run($member->tenantId, fn (Connection $connection): AgentPlanResource => $this->resource(
            $update->handle($connection, $member, $plan, $seq, $version, $operation, $key, $value, $now), $plans, $member, $connection, $now,
        )));
    }

    /**
     * Підтвердити план.
     *
     * `version` — версія картки, яку бачив майстер, `item_seqs` — підтверджені пункти (без поля — усі увімкнені).
     * Сервер бере lock-и зачеплених майстрів і дат, перевіряє кожен пункт ще раз без кешу й виконує групами тими самими
     * діями, що й ручний інтерфейс. Якщо щось змінилося від показу картки (слот щойно зайняли, на закритий день
     * з'явився запис) — 409 `plan_stale` з оновленою карткою (нова версія), нічого не змінено. Відповідь — картка
     * результату (`status` executed чи partially_executed, `exec_status` пунктів). Повтор з тим самим
     * `Idempotency-Key` — та сама відповідь; нова спроба після 409 — з новим ключем.
     *
     * @throws NotFoundHttpException
     * @throws ValidationException
     * @throws PlanStale
     * @throws PlanExpired
     * @throws UndoConflict
     */
    public function confirm(string $plan, ConfirmPlanRequest $request, MemberDirectory $members, TenantDb $db, Plans $plans, ConfirmPlan $confirm): AgentPlanResource
    {
        $member = $this->member($members);
        $now = CarbonImmutable::now();
        $key = (string) $request->header('Idempotency-Key');

        return $this->guard(fn (): AgentPlanResource => $db->run($member->tenantId, fn (Connection $connection): AgentPlanResource => $this->resource(
            $confirm->handle($connection, $member, $plan, (int) $request->validated('version'), $request->seqs(), $key, PlanConfirmedVia::App, $now), $plans, $member, $connection, $now,
        )));
    }

    /**
     * Відхилити план.
     *
     * Нічого не змінюється; план стає `rejected`. Повтор — той самий план.
     *
     * @throws NotFoundHttpException
     * @throws PlanStale
     * @throws PlanExpired
     */
    public function reject(string $plan, MemberDirectory $members, TenantDb $db, Plans $plans, RejectPlan $reject): AgentPlanResource
    {
        $member = $this->member($members);
        $now = CarbonImmutable::now();

        return $this->guard(fn (): AgentPlanResource => $db->run($member->tenantId, fn (Connection $connection): AgentPlanResource => $this->resource(
            $reject->handle($connection, $member, $plan, $now), $plans, $member, $connection, $now,
        )));
    }

    /**
     * Відкотити план.
     *
     * Snackbar «Відмінити» чи журнал: зворотні дії останнього виконаного плану користувача (не старшого за 24 год)
     * виконуються одразу. Створений запис скасовується, скасований — повертається в попередній статус, перенесений —
     * на старий час, зміна розкладу прибирається. Якщо щось змінили після дії (запис перенесли, слот зайняли) — 409
     * `undo_conflict` з поясненням, нічого не змінено. Відповідь — виконаний план відкату.
     *
     * @throws NotFoundHttpException
     * @throws UndoConflict
     */
    public function undo(string $plan, MemberDirectory $members, TenantDb $db, Plans $plans, UndoPlan $undo): AgentPlanResource
    {
        $member = $this->member($members);
        $now = CarbonImmutable::now();

        return $this->guard(fn (): AgentPlanResource => $db->run($member->tenantId, fn (Connection $connection): AgentPlanResource => $this->resource(
            $undo->handle($connection, $member, $plan, $now), $plans, $member, $connection, $now,
        )));
    }

    private function member(MemberDirectory $members): Member
    {
        return $members->current() ?? throw new AccessDeniedHttpException;
    }

    private function resource(ActionPlan $plan, Plans $plans, Member $member, Connection $connection, CarbonImmutable $now): AgentPlanResource
    {
        $run = $plans->run($connection, $member, $now);

        return new AgentPlanResource($plan, $plans->card($plan, $now, $run->timezone()), $now);
    }

    /**
     * Доменні відмови плану → problem+json (арх. 7.11).
     *
     * @param  Closure(): AgentPlanResource  $fn
     *
     * @throws NotFoundHttpException
     * @throws PlanStale
     * @throws PlanExpired
     * @throws UndoConflict
     */
    private function guard(Closure $fn): AgentPlanResource
    {
        try {
            return $fn();
        } catch (PlanNotFound) {
            throw new NotFoundHttpException;
        } catch (PlanNotOpen $e) {
            throw $e->reason === PlanNotOpen::EXPIRED ? new PlanExpired($e->card) : new PlanStale($e->card);
        } catch (UndoRejected $e) {
            throw new UndoConflict($e->reason, $e->card);
        }
    }
}
