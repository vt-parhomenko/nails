<?php

namespace App\Modules\Ai\Journal;

use App\Modules\Ai\Data\ActionLogEntry;
use App\Modules\Ai\Data\ActionLogFilter;
use App\Modules\Ai\Data\ActionLogPlan;
use App\Modules\Ai\Enums\ActionLogActor;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\PlanUndo;
use App\Modules\Ai\Policies\ActionLogPolicy;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use LogicException;
use stdClass;

/**
 * Журнал дій для застосунку майстра (GET /action-log, задача 1.6.6, арх. 8.5.6, 8.18): рядки action_log тенанта від
 * найновішого, курсорними сторінками, з людськими текстами (ActionLogText) і планом помічника, до якого рядок належить, —
 * з тим, чи можна відкотити цей план з журналу зараз і чому ні (ті самі правила, що в POST /agent/plans/{id}/undo).
 *
 * Видимість (арх. 5.6): власниця бачить усі дії тенанта (свої, майстрів, помічника, клієнток, системи й підтримки);
 * майстер студії — лише свої (user_id: сам чи через помічника). Порядок — за id рядка (UUIDv7, порядок вставки), тож
 * курсор — лише id.
 */
final readonly class ActionLogFeed
{
    private const array COLUMNS = ['id', 'occurred_at', 'actor_type', 'actor_id', 'user_id', 'plan_id', 'entity_type', 'entity_id', 'operation', 'before', 'after', 'reversible'];

    public function __construct(
        private ActionLogPolicy $policy,
        private ActionLogText $text,
        private StaffAppointments $appointments,
        private ClientDirectory $clients,
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
    ) {}

    /**
     * @return CursorPaginator<int, ActionLogEntry>
     */
    public function page(Connection $db, Member $member, ActionLogFilter $filter, CarbonImmutable $now): CursorPaginator
    {
        $kinds = array_values(array_unique(array_map(
            static fn (ActorKind $kind): string => $kind->value,
            array_merge(...array_map(static fn (ActionLogActor $actor): array => $actor->kinds(), $filter->actors)),
        )));

        $page = $db->table('action_log')
            ->select(self::COLUMNS)
            ->when(! $this->policy->viewAll($member), fn ($query) => $query->where('user_id', $member->userId))
            ->when($kinds !== [], fn ($query) => $query->whereIn('actor_type', $kinds))
            ->when($filter->staffId !== null, fn ($query) => $query
                ->whereIn('actor_type', [ActorKind::Staff->value, ActorKind::MasterAgent->value])
                ->where('actor_id', $filter->staffId))
            ->when($filter->planId !== null, fn ($query) => $query->where('plan_id', $filter->planId))
            ->orderByDesc('id')
            ->cursorPaginate($filter->perPage, ['*'], 'cursor', $filter->cursor);

        if (! $page instanceof CursorPaginator) {
            throw new LogicException('The query builder returned an unexpected cursor paginator.');
        }

        $rows = [];

        foreach ($page->items() as $row) {
            if ($row instanceof stdClass) {
                $rows[] = LoggedRow::fromDatabase($row);
            }
        }

        // Наступний курсор paginator бере з id останнього елемента — у ActionLogEntry він той самий.
        $page->setCollection(new Collection($this->entries($db, $member, $rows, $now)));

        return $page;
    }

    /**
     * @param  list<LoggedRow>  $rows
     * @return list<ActionLogEntry>
     */
    private function entries(Connection $db, Member $member, array $rows, CarbonImmutable $now): array
    {
        if ($rows === []) {
            return [];
        }

        $timezone = $this->tenants->timezone($member->tenantId) ?? (string) config('app.timezone');
        $names = $this->names($member, $rows, $timezone);
        $plans = $this->plans($db, $member, $rows, $now, $timezone);

        return array_map(fn (LoggedRow $row): ActionLogEntry => new ActionLogEntry(
            id: $row->id,
            occurredAt: $row->occurredAt->setTimezone($names->timezone),
            actor: $row->actor,
            actorLabel: $this->text->actor($row, $names),
            isAssistant: $row->actor === ActorKind::MasterAgent || $row->actor === ActorKind::ClientAgent,
            isMe: $row->userId !== null && $row->userId === $member->userId,
            actorStaffId: in_array($row->actor, [ActorKind::Staff, ActorKind::MasterAgent], true) ? $row->actorId : null,
            operation: $row->operation,
            entityType: $row->entityType,
            entityId: $row->entityId,
            title: $this->text->title($row),
            details: $this->text->details($row, $names),
            reversible: $row->reversible,
            plan: $row->planId === null ? null : ($plans[$row->planId] ?? null),
        ), $rows);
    }

    /**
     * Імена сторінки кількома запитами через контракти модулів.
     *
     * @param  list<LoggedRow>  $rows
     */
    private function names(Member $member, array $rows, string $timezone): LoggedNames
    {
        $of = static fn (string $type): array => array_values(array_unique(array_map(
            static fn (LoggedRow $row): string => $row->entityId,
            array_filter($rows, static fn (LoggedRow $row): bool => $row->entityType === $type),
        )));

        $appointments = $this->appointments->digestsOf($member, $of('appointment'));
        $clients = $this->clients->visibleSummaries($member, $of('client'));

        $staffIds = $of('staff');

        foreach ($rows as $row) {
            if ($row->actorId !== null && in_array($row->actor, [ActorKind::Staff, ActorKind::MasterAgent], true)) {
                $staffIds[] = $row->actorId;
            }

            if (($staffId = $row->string('staff_id')) !== null) {
                $staffIds[] = $staffId;
            }
        }

        foreach ($appointments as $digest) {
            $staffIds[] = $digest->staffId;
        }

        $staff = [];

        foreach (array_unique($staffIds) as $staffId) {
            $staffMember = $this->tenants->staffMember($staffId);

            if ($staffMember !== null) {
                $staff[$staffId] = $staffMember->displayName;
            }
        }

        $services = [];

        foreach ($of('service') as $serviceId) {
            $service = $this->services->find($serviceId);

            if ($service !== null) {
                $services[$serviceId] = $service->name;
            }
        }

        return new LoggedNames(
            viewer: $member,
            timezone: $timezone,
            appointments: $appointments,
            clients: $clients,
            staff: $staff,
            services: $services,
        );
    }

    /**
     * Плани помічника рядків сторінки й чи можна відкотити кожен з журналу зараз.
     *
     * @param  list<LoggedRow>  $rows
     * @return array<string, ActionLogPlan>
     */
    private function plans(Connection $db, Member $member, array $rows, CarbonImmutable $now, string $timezone): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (LoggedRow $row): ?string => $row->planId, $rows))));

        if ($ids === []) {
            return [];
        }

        $found = PlanRows::findMany($db, $ids);
        $last = PlanUndo::lastExecutedId($db, $member);
        $reversible = PlanUndo::withReversibleChanges($db, $ids);
        $plans = [];

        foreach ($found as $id => $plan) {
            $reason = $this->undoRefusal($member, $plan, $last, $reversible, $now);

            $plans[$id] = new ActionLogPlan(
                id: $plan->id,
                title: $plan->title,
                origin: $plan->origin,
                status: $plan->effectiveStatus($now),
                undoesPlanId: $plan->undoesPlanId,
                revertedByPlanId: $plan->revertedByPlanId,
                undoAvailable: $reason === null,
                undoReason: $reason,
                undoMessage: $reason === null ? null : (string) __('action_log.undo.'.$reason, ['hours' => max(1, (int) config('ai.master.undo_hours', 24))]),
                undoUntil: $reason === null ? PlanUndo::until($plan)?->setTimezone($timezone) : null,
            );
        }

        return $plans;
    }

    /**
     * Чому план не відкотити з журналу (код) або null: чужий план — not_yours (POST …/undo відповість 404), далі ті
     * самі правила, що й UndoPlan, і nothing — у плані немає жодної зворотної зміни.
     *
     * @param  list<string>  $reversible
     */
    private function undoRefusal(Member $member, ActionPlan $plan, ?string $last, array $reversible, CarbonImmutable $now): ?string
    {
        if (! $this->policy->undo($member, $plan)) {
            return 'not_yours';
        }

        return PlanUndo::refusalGiven($plan, $last, $now) ?? (in_array($plan->id, $reversible, true) ? null : 'nothing');
    }
}
