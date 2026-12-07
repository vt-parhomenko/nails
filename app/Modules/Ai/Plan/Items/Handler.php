<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Data\SlotOption;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Exceptions\RestoreRejected;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Exceptions\ClientPhoneTaken;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Scheduling\Exceptions\ScheduleExceptionNotFound;
use App\Platform\Support\LocalDateRange;
use App\Platform\Support\VersionConflict;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Спільне для типів пунктів (задача 1.5.6): тексти дат, найближчий вільний час, перетворення очікуваних відмов доменних
 * Actions на conflict пункту й записи, що після зміни розкладу опиняються поза робочим часом.
 */
abstract class Handler implements ItemHandler
{
    public function __construct(
        protected readonly StaffAppointments $appointments,
        protected readonly Availability $availability,
    ) {}

    protected static function date(string $date, bool $capitalize = false): string
    {
        return AgentText::date($date, $capitalize);
    }

    /**
     * Очікувана відмова доменної Action → conflict пункту з поясненням; інше — далі (збій).
     *
     * @throws Throwable
     */
    protected function rejection(PlanRun $run, Throwable $e): ItemRejected
    {
        return match (true) {
            $e instanceof ItemRejected => $e,
            $e instanceof SlotUnavailable => ItemRejected::conflict('slot_taken', (string) __('agent.plan.problem.slot_taken'), $this->alternatives($run, $e->alternatives)),
            $e instanceof InvalidSelection => ItemRejected::conflict('invalid_selection', $e->getMessage()),
            $e instanceof ValidationException => ItemRejected::conflict('invalid', (string) (collect($e->errors())->flatten()->first() ?? $e->getMessage())),
            $e instanceof VersionConflict => ItemRejected::conflict('changed', (string) __('agent.plan.problem.changed')),
            $e instanceof InvalidStatusTransition => ItemRejected::conflict('not_active', (string) __('agent.plan.problem.not_active')),
            $e instanceof AppointmentNotFound, $e instanceof ScheduleExceptionNotFound, $e instanceof ClientNotFound => ItemRejected::conflict('not_found', (string) __('agent.plan.problem.not_found')),
            $e instanceof ConcurrentAppointmentChange => ItemRejected::conflict('busy', (string) __('agent.plan.problem.busy')),
            $e instanceof RestoreRejected => ItemRejected::conflict('undo_'.$e->reason->value, (string) __('agent.plan.problem.undo_'.$e->reason->value)),
            $e instanceof ClientPhoneTaken => ItemRejected::conflict('phone_taken', (string) __('agent.plan.problem.phone_taken')),
            default => throw $e,
        };
    }

    /**
     * @param  list<SlotOption>  $options
     * @return list<array{start: string, date: string, time: string, recommended: bool}>
     */
    protected function alternatives(PlanRun $run, array $options): array
    {
        return array_map(static fn (SlotOption $o): array => [
            'start' => $o->start->setTimezone($run->timezone())->toIso8601String(),
            'date' => $run->localDate($o->start),
            'time' => $run->clock($o->start),
            'recommended' => false,
        ], $options);
    }

    /**
     * Активні записи майстра на дату, ядро яких після зміни розкладу не вміщується в робочий час (арх. 8.5.7, сценарій 1:
     * «запис Віки о 10:00 поза новими годинами»; вихідний — усі записи дня).
     *
     * @return list<AppointmentDigest>
     */
    protected function outsideHours(PlanRun $run, string $staffId, string $date): array
    {
        $tz = $run->timezone();
        $range = LocalDateRange::fromStrings($date, $date);
        $digests = $this->appointments->digests($run->member, new AppointmentDigestQuery(
            from: $range->startsAt($tz),
            to: $range->endsAt($tz),
            staffId: $staffId,
            statuses: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
            limit: AppointmentDigestQuery::MAX_LIMIT,
        ));

        return array_values(array_filter($digests, fn (AppointmentDigest $a): bool => ! $this->availability->withinWorkingHours(
            $staffId,
            $a->startsAt,
            max(1, intdiv($a->endsAt->getTimestamp() - $a->startsAt->getTimestamp(), 60)),
        )));
    }

    /**
     * «Оля 11:00, Марта 15:00».
     *
     * @param  list<AppointmentDigest>  $appointments
     */
    protected function appointmentList(PlanRun $run, array $appointments): string
    {
        return implode(', ', array_map(static fn (AppointmentDigest $a): string => AgentText::shortName($a->clientName).' '.$run->clock($a->startsAt), $appointments));
    }

    protected static function moment(mixed $iso): ?CarbonImmutable
    {
        if (! is_string($iso) || $iso === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($iso);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    protected static function text(array $preview, string $key): string
    {
        $value = $preview[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
