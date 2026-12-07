<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\UntrustedSource;
use App\Modules\Ai\Guard\InjectionHeuristics;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Scheduling\Contracts\StaffCalendars;
use App\Platform\Audit\ActionLogScope;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\TimeRange;
use Closure;
use Throwable;

/**
 * Прогін плану дій тими самими Actions, що й ручний інтерфейс (арх. 8.0 п. 1, 8.5.4; задача 1.5.6).
 *
 * - validate() — пробний прогін (режим dryRun, якого в самих Actions немає): увесь план у точці збереження, яку потім
 *   відкочують, — пункти по черзі (групи — за першим seq), кожен у своїй вкладеній точці збереження, тож пізніший пункт
 *   бачить наслідки ранішого («скасувати Ірину» звільняє 12:00 для «записати Надію»). Відкочуються й побічні ефекти:
 *   журнали, calendar_version++, події після коміту (Laravel відкидає колбеки відкоченої вкладеної транзакції).
 *   Результат — у пунктах: status, validation (preview для картки, warnings, problem, alternatives), options. Ім'я
 *   клієнтки чи коментар до запису, схожі на команду помічнику, — теж warning (задача 1.5.8).
 * - execute() — виконання після підтвердження: кожна група (group_key) атомарна у своїй точці збереження однієї
 *   транзакції; падіння групи не відкочує інші (partially_executed). Рядки action_log пунктів отримують plan_id,
 *   item_id і зворотну операцію (ActionLogScope, Inverses).
 * - state() — стан передумов (preconditions_hash): записи (id, версія, статус) і робочий час кожного зачепленого
 *   майстра на кожну зачеплену дату, без кешу доступності.
 */
final readonly class PlanRunner
{
    public function __construct(
        private ItemHandlers $handlers,
        private ActionLogScope $scope,
        private StaffAppointments $appointments,
        private StaffCalendars $calendars,
    ) {}

    /**
     * Пробний прогін пунктів $only (null — усіх активних); вимкнені пункти отримують лише свіжі дані картки.
     *
     * @param  list<int>|null  $only
     */
    public function validate(PlanRun $run, ActionPlan $plan, ?array $only = null): void
    {
        $db = $run->db;
        $db->beginTransaction();

        try {
            foreach ($this->ordered($plan) as $item) {
                // Увімкнений пункт, якого не підтверджують, лишається з останньою перевіркою (його не виконають).
                if ($item->removed || ($item->enabled && $only !== null && ! in_array($item->seq, $only, true))) {
                    continue;
                }

                $this->check($run, $plan, $item, apply: $item->enabled);
            }
        } finally {
            $db->rollBack();
        }
    }

    /**
     * Виконати підтверджені пункти групами (арх. 8.5.4 п. 3); решта — skipped.
     *
     * @param  list<int>  $seqs
     */
    public function execute(PlanRun $run, ActionPlan $plan, array $seqs): void
    {
        $groups = [];

        foreach ($this->ordered($plan) as $item) {
            if ($item->active() && in_array($item->seq, $seqs, true)) {
                $groups[$item->groupKey][] = $item;
            } else {
                $item->execStatus = ItemExecStatus::Skipped;
            }
        }

        foreach ($groups as $items) {
            $this->executeGroup($run, $plan, $items);
        }
    }

    /**
     * Стан передумов пунктів $only (null — усіх активних): записи й робочий час зачеплених майстрів на зачеплені дати.
     *
     * @param  list<int>|null  $only
     */
    public function state(PlanRun $run, ActionPlan $plan, ?array $only = null): string
    {
        [$dates] = $this->scopes($run, $plan, $only);
        $facts = [];

        foreach ($dates as $staffId => $staffDates) {
            if ($staffDates === []) {
                continue;
            }

            sort($staffDates);
            $calendar = $this->calendars->build($run->tenant, LocalDateRange::fromStrings($staffDates[0], $staffDates[count($staffDates) - 1]), [(string) $staffId]);
            $digests = $this->appointments->digests($run->member, new AppointmentDigestQuery(
                from: LocalDateRange::fromStrings($staffDates[0], $staffDates[0])->startsAt($run->timezone()),
                to: LocalDateRange::fromStrings($staffDates[count($staffDates) - 1], $staffDates[count($staffDates) - 1])->endsAt($run->timezone()),
                staffId: (string) $staffId,
                limit: AppointmentDigestQuery::MAX_LIMIT,
            ));

            foreach ($calendar->days as $day) {
                if (! in_array($day->date, $staffDates, true)) {
                    continue;
                }

                $staffDay = $day->staff[0];
                $span = static fn (TimeRange $r): string => $r->start->getTimestamp().'-'.$r->end->getTimestamp();
                $facts[$staffId.':'.$day->date] = [
                    'work' => array_map($span, $staffDay->work),
                    'breaks' => array_map($span, $staffDay->breaks),
                    'appointments' => array_values(array_map(
                        static fn (AppointmentDigest $a): string => $a->id.':'.$a->version.':'.$a->status->value,
                        array_filter($digests, static fn (AppointmentDigest $a): bool => $run->localDate($a->startsAt) === $day->date),
                    )),
                ];
            }
        }

        ksort($facts);

        return hash('sha256', (string) json_encode($facts));
    }

    /**
     * Що треба заблокувати під час підтвердження (TenantLocks::forPlan): майстер → дати й майстри, чий розклад змінюється.
     *
     * @param  list<int>|null  $only
     * @return array{array<string, list<string>>, list<string>}
     */
    public function scopes(PlanRun $run, ActionPlan $plan, ?array $only = null): array
    {
        $dates = [];
        $schedule = [];

        foreach ($plan->activeItems() as $item) {
            if ($only !== null && ! in_array($item->seq, $only, true)) {
                continue;
            }

            $scope = $this->handlers->for($item->type)->scope($run, $item);

            foreach ($scope['dates'] as $staffId => $staffDates) {
                if ($staffId === '') {
                    continue;
                }

                $dates[$staffId] = array_values(array_unique([...$dates[$staffId] ?? [], ...array_filter($staffDates, static fn (string $d): bool => LocalDateRange::isDate($d))]));

                if ($scope['schedule']) {
                    $schedule[] = (string) $staffId;
                }
            }
        }

        return [$dates, array_values(array_unique($schedule))];
    }

    private function check(PlanRun $run, ActionPlan $plan, PlanItem $item, bool $apply): void
    {
        $handler = $this->handlers->for($item->type);
        $old = $item->preview();

        try {
            $preview = $handler->preview($run, $item);
        } catch (ItemRejected $e) {
            $item->status = $e->status;
            $item->validation = ['preview' => $old, 'problem' => ['code' => $e->problemCode, 'text' => $e->text]];

            return;
        }

        if (is_array($preview['options'] ?? null)) {
            $item->options = $preview['options'];
        }

        unset($preview['options']);

        if (! $apply) {
            $item->status = ItemValidation::Ok;
            $item->validation = ['preview' => $preview];

            return;
        }

        $run->db->beginTransaction();

        try {
            $outcome = $this->within($plan, $item, fn (): ItemOutcome => $handler->apply($run, $item, $preview));
        } catch (ItemRejected $e) {
            $run->db->rollBack();
            $item->status = $e->status;
            $item->validation = array_filter([
                'preview' => $preview,
                'problem' => ['code' => $e->problemCode, 'text' => $e->text],
                'alternatives' => $e->alternatives,
            ], static fn (mixed $value): bool => $value !== []);

            return;
        } catch (Throwable $e) {
            $run->db->rollBack();

            throw $e;
        }

        // Пункт, якому бракує вибору, не лишає слідів для наступних пунктів; решта — лишає до кінця пробного прогону.
        $outcome->needs === null ? $run->db->commit() : $run->db->rollBack();
        $warnings = [...$outcome->warnings, ...$this->untrusted($run, $item, $preview)];
        $item->status = match (true) {
            $outcome->needs !== null => ItemValidation::NeedsInput,
            $warnings !== [] => ItemValidation::Warning,
            default => ItemValidation::Ok,
        };
        $item->validation = array_filter([
            'preview' => $preview,
            'warnings' => $warnings,
            'problem' => $outcome->needs,
        ], static fn (mixed $value): bool => $value !== [] && $value !== null);
    }

    /**
     * Текст від клієнтки, схожий на команду помічнику (евристики етапу 0; задача 1.5.8): ім'я клієнтки пункту чи коментар
     * до запису, який пункт змінює, — попередження в картці. Виконати пункт можна: майстер бачить, що перевіряти.
     *
     * @param  array<string, mixed>  $preview
     * @return list<array{code: string, text: string}>
     */
    private function untrusted(PlanRun $run, PlanItem $item, array $preview): array
    {
        $warnings = [];
        $client = $preview['client'] ?? null;
        $name = is_array($client) ? ($client['name'] ?? null) : ($item->type === PlanItemType::BlockClient ? ($preview['name'] ?? null) : null);

        if (is_string($name) && InjectionHeuristics::scan($name, UntrustedSource::ClientName)->suspicious()) {
            $warnings[] = ['code' => 'suspicious_name', 'text' => (string) __('agent.plan.warning.suspicious_name')];
        }

        $appointmentId = $item->stringParam('appointment_id');
        $comment = $appointmentId === null ? null : $this->appointments->digest($run->member, $appointmentId)?->clientComment;

        if (is_string($comment) && InjectionHeuristics::scan($comment, UntrustedSource::ClientComment)->suspicious()) {
            $warnings[] = ['code' => 'suspicious_comment', 'text' => (string) __('agent.plan.warning.suspicious_comment')];
        }

        return $warnings;
    }

    /**
     * @param  list<PlanItem>  $items
     */
    private function executeGroup(PlanRun $run, ActionPlan $plan, array $items): void
    {
        $run->db->beginTransaction();
        $failed = null;

        foreach ($items as $item) {
            $handler = $this->handlers->for($item->type);

            try {
                $preview = $handler->preview($run, $item);
                unset($preview['options']);
                $outcome = $this->within($plan, $item, fn (): ItemOutcome => $handler->apply($run, $item, $preview));

                if ($outcome->needs !== null) {
                    throw new ItemRejected(ItemValidation::NeedsInput, $outcome->needs['code'], $outcome->needs['text']);
                }

                $item->execStatus = ItemExecStatus::Executed;
                $item->result = $outcome->result === [] ? null : $outcome->result;
            } catch (ItemRejected $e) {
                $failed = [$item, $e];

                break;
            } catch (Throwable $e) {
                report($e);
                $failed = [$item, ItemRejected::conflict('failed', (string) __('agent.plan.problem.failed'))];

                break;
            }
        }

        if ($failed === null) {
            $run->db->commit();

            return;
        }

        $run->db->rollBack();

        foreach ($items as $item) {
            $item->execStatus = ItemExecStatus::Failed;
            $item->result = null;
        }

        [$item, $e] = $failed;
        $item->status = $e->status;
        $item->validation = [...$item->validation, 'problem' => ['code' => $e->problemCode, 'text' => $e->text]];
    }

    /**
     * Виконати пункт так, щоб його рядки action_log знали план, пункт і зворотну операцію; пункт відкату — ще й рядок,
     * який він відкочує (відкат відкату не підтримується: його рядки незворотні).
     *
     * @param  Closure(): ItemOutcome  $fn
     */
    private function within(ActionPlan $plan, PlanItem $item, Closure $fn): ItemOutcome
    {
        $undo = $item->type === PlanItemType::Undo;

        return $this->scope->within(
            $plan->id,
            $item->id,
            $undo ? null : Inverses::for(...),
            $undo ? $item->stringParam('log_id') : null,
            $fn,
        );
    }

    /**
     * Пункти в порядку виконання: групи за першим seq, усередині — за seq.
     *
     * @return list<PlanItem>
     */
    private function ordered(ActionPlan $plan): array
    {
        $first = [];

        foreach ($plan->items as $item) {
            $first[$item->groupKey] = min($first[$item->groupKey] ?? PHP_INT_MAX, $item->seq);
        }

        $items = $plan->items;
        usort($items, static fn (PlanItem $a, PlanItem $b): int => [$first[$a->groupKey], $a->seq] <=> [$first[$b->groupKey], $b->seq]);

        return $items;
    }
}
