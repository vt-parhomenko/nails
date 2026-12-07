<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\AiFeedbackKind;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Events\ActionPlanChanged;
use App\Modules\Ai\Exceptions\PlanNotFound;
use App\Modules\Ai\Exceptions\PlanNotOpen;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\BroadcastText;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRows;
use App\Modules\Ai\Plan\Plans;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;

/**
 * Правка пункту картки (PATCH /agent/plans/{id}/items/{seq}, арх. 8.5.1 крок 8; задача 1.5.6): майстер обирає
 * клієнтку чи інший час (select), вмикає пункт чи «повідомити» (toggle), змінює текст розсилки чи години дня (edit),
 * прибирає отримувачку (exclude). Далі — повторний пробний прогін усього плану, нова версія картки, ai_feedback
 * (edited) і plan.updated. План — під FOR UPDATE: правка й підтвердження того самого плану серіалізуються.
 *
 * Застаріла версія (If-Match), відхилений, замінений чи виконаний план — PlanNotOpen stale; прострочений — expired.
 */
final readonly class UpdatePlanItem
{
    public const array OPERATIONS = ['select', 'toggle', 'edit', 'exclude'];

    public function __construct(
        private Plans $plans,
        private RecordAiFeedback $feedback,
        private Dispatcher $events,
    ) {}

    /**
     * @throws PlanNotFound
     * @throws PlanNotOpen
     * @throws ValidationException
     */
    public function handle(Connection $db, Member $member, string $planId, int $seq, int $expectedVersion, string $operation, string $key, mixed $value, CarbonImmutable $now): ActionPlan
    {
        $plan = PlanRows::findForUser($db, $planId, $member->userId, lock: true) ?? throw new PlanNotFound;
        $run = $this->plans->run($db, $member, $now);
        self::assertOpen($plan, $expectedVersion, $now, fn (): array => $this->plans->card($plan, $now, $run->timezone()));
        $item = $plan->item($seq);

        if ($item === null || $item->removed) {
            throw new PlanNotFound;
        }

        $before = self::snapshot($item);
        $this->apply($item, $operation, $key, $value);
        $this->plans->revalidate($run, $plan);
        $plan->version++;
        $card = $this->plans->save($run, $plan);
        $this->feedback->handle($db, $plan->tenantId, AiFeedbackKind::Edited, [
            'seq' => $seq, 'operation' => $operation, 'key' => $key, 'before' => $before, 'after' => self::snapshot($item),
        ], $plan->turnId, $plan->id, $item->id, $member->userId);
        $this->events->dispatch(new ActionPlanChanged($plan->tenantId, $member->userId, $plan->id, 'plan.updated', $card));

        return $plan;
    }

    /**
     * План відкритий для правок і підтвердження: proposed, не прострочений, та сама версія.
     *
     * @param  Closure(): array<string, mixed>  $card
     *
     * @throws PlanNotOpen
     */
    public static function assertOpen(ActionPlan $plan, int $expectedVersion, CarbonImmutable $now, Closure $card): void
    {
        $status = $plan->effectiveStatus($now);

        if ($status === PlanStatus::Expired) {
            throw new PlanNotOpen(PlanNotOpen::EXPIRED, $card());
        }

        if ($status !== PlanStatus::Proposed || $plan->version !== $expectedVersion) {
            throw new PlanNotOpen(PlanNotOpen::STALE, $card());
        }
    }

    /**
     * @throws ValidationException
     */
    private function apply(PlanItem $item, string $operation, string $key, mixed $value): void
    {
        $invalid = static fn (string $message): ValidationException => ValidationException::withMessages(['value' => $message]);

        match ([$operation, $key]) {
            ['toggle', 'enabled'] => $item->enabled = is_bool($value) ? $value : throw $invalid((string) __('agent.plan.patch.boolean')),
            ['toggle', 'notify_client'] => in_array($item->type, [PlanItemType::CancelAppointment, PlanItemType::RescheduleAppointment], true) && is_bool($value)
                ? $item->params['notify_client'] = $value
                : throw $invalid((string) __('agent.plan.patch.unsupported')),
            ['select', 'client'] => $item->type === PlanItemType::CreateAppointment && is_string($value)
                && in_array($value, array_column(array_filter((array) ($item->options['client'] ?? []), 'is_array'), 'value'), true)
                ? $item->selectedOption = $value
                : throw $invalid((string) __('agent.plan.patch.unknown_option')),
            ['select', 'start'] => in_array($item->type, [PlanItemType::CreateAppointment, PlanItemType::RescheduleAppointment], true) && is_string($value)
                && in_array($value, array_column($item->alternatives(), 'start'), true)
                ? $item->params['start'] = $value
                : throw $invalid((string) __('agent.plan.patch.unknown_option')),
            ['edit', 'text'], ['edit', 'sms_text'] => $item->type === PlanItemType::SendBroadcast && is_string($value)
                && BroadcastText::problem($value, $key === 'text' ? BroadcastText::TEXT_MAX : BroadcastText::SMS_MAX) === null
                ? $item->params[$key] = trim($value)
                : throw $invalid((string) __('agent.plan.patch.text')),
            ['edit', 'work'], ['edit', 'breaks'] => $item->type === PlanItemType::SetScheduleOverride
                ? $item->params[$key] = self::intervals($value) ?? throw $invalid((string) __('agent.plan.patch.intervals'))
                : throw $invalid((string) __('agent.plan.patch.unsupported')),
            ['exclude', 'recipient'] => $item->type === PlanItemType::SendBroadcast && is_string($value)
                && in_array($value, array_column(array_filter((array) $item->param('recipients'), 'is_array'), 'client_id'), true)
                ? $item->params['excluded'] = array_values(array_unique([...(array) $item->param('excluded'), $value]))
                : throw $invalid((string) __('agent.plan.patch.unknown_option')),
            default => throw ValidationException::withMessages(['key' => (string) __('agent.plan.patch.unsupported')]),
        };
    }

    /**
     * Нові години дня: [{start, end}] HH:MM, start < end.
     *
     * @return list<array{start: string, end: string}>|null
     */
    private static function intervals(mixed $value): ?array
    {
        if (! is_array($value)) {
            return null;
        }

        $intervals = [];

        foreach ($value as $interval) {
            $start = is_array($interval) ? ($interval['start'] ?? null) : null;
            $end = is_array($interval) ? ($interval['end'] ?? null) : null;

            if (! is_string($start) || ! is_string($end) || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start) !== 1
                || preg_match('/^([01]\d|2[0-3]):[0-5]\d$|^24:00$/', $end) !== 1 || $end <= $start) {
                return null;
            }

            $intervals[] = ['start' => $start, 'end' => $end];
        }

        return $intervals;
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(PlanItem $item): array
    {
        return ['enabled' => $item->enabled, 'selected_option' => $item->selectedOption, 'params' => $item->params];
    }
}
