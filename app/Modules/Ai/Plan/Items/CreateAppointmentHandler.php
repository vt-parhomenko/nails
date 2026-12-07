<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Agent\AgentText;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\ItemOutcome;
use App\Modules\Ai\Plan\ItemRejected;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Ai\Plan\PlanRun;
use App\Modules\Booking\Actions\CreateStaffAppointment;
use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Booking\Contracts\StaffAppointments;
use App\Modules\Booking\Data\AppointmentDigest;
use App\Modules\Booking\Data\AppointmentDigestQuery;
use App\Modules\Booking\Data\CreatedAppointment;
use App\Modules\Booking\Data\StaffBooking;
use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Clients\Actions\RememberClientAlias;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Support\LocalDateRange;
use Carbon\CarbonImmutable;
use Closure;
use Throwable;

/**
 * create_appointment (propose_booking, арх. 8.5.3, 8.5.5, 8.5.7 сценарії 3–4): запис майстром через ту саму
 * CreateStaffAppointment, що й POST /appointments (джерело staff_voice). Клієнтка — обрана ({id}), кілька кандидаток
 * ({candidates} → вибір у картці, needs_input; закріплена розмовна назва — обрана заздалегідь, поруч «Інша Олена?») або
 * нова ({new}). Поза графіком — warning (картку з попередженням майстер підтверджує явно), чорний список і ще один запис
 * того ж дня — warning, зайнятий час — conflict з найближчими вільними вікнами. Вибір клієнтки з кандидаток після
 * виконання запам'ятовується як розмовна назва (RememberClientAlias, арх. 8.5.5 п. 7).
 */
final class CreateAppointmentHandler extends Handler
{
    public function __construct(
        StaffAppointments $appointments,
        Availability $availability,
        private readonly ClientDirectory $clients,
        private readonly ClientAppointments $clientAppointments,
        private readonly CreateStaffAppointment $create,
        private readonly RememberClientAlias $remember,
    ) {
        parent::__construct($appointments, $availability);
    }

    public function scope(PlanRun $run, PlanItem $item): array
    {
        $start = self::moment($item->param('start'));

        return ['dates' => $start === null ? [] : [(string) $item->stringParam('staff_id') => [$run->localDate($start)]], 'schedule' => false];
    }

    public function preview(PlanRun $run, PlanItem $item): array
    {
        $staffId = (string) $item->stringParam('staff_id');
        $start = self::moment($item->param('start')) ?? throw ItemRejected::conflict('invalid', (string) __('agent.plan.problem.invalid_time'));
        $date = $run->localDate($start);
        $spec = $this->availability->serviceSpec(new AvailabilityQuery(
            staffId: $staffId,
            serviceId: (string) $item->stringParam('service_id'),
            from: $date,
            to: $date,
            audience: Audience::Staff,
            now: $run->now,
            addonIds: array_values(array_map('strval', (array) $item->param('addon_ids'))),
        )) ?? throw ItemRejected::conflict('service_unavailable', (string) __('agent.plan.problem.service_unavailable'));

        $client = (array) $item->param('client');
        $candidates = array_values(array_map('strval', (array) ($client['candidates'] ?? [])));
        $chosen = $this->chosen($item);
        $summaries = $this->clients->summaries(array_values(array_unique(array_filter([...$candidates, $chosen], 'is_string'))));
        $digests = $candidates === [] ? [] : $this->clientAppointments->visitDigests($run->member, $candidates, $run->now);
        $options = [];

        foreach ($candidates as $id) {
            $summary = $summaries[$id] ?? null;

            if ($summary === null) {
                continue;
            }

            $digest = $digests[$id] ?? null;
            $hint = array_filter([
                $digest?->lastVisitAt === null ? null : $digest->lastVisitAt->setTimezone($run->timezone())->format('d.m'),
                $digest?->lastServiceNames === null || $digest->lastServiceNames === [] ? null : mb_strtolower($digest->lastServiceNames[0]),
                AgentText::phoneTail($summary->phoneE164),
            ]);
            $options[] = ['value' => $id, 'label' => $summary->displayName, 'hint' => $hint === [] ? (string) __('agent.plan.no_visits') : implode(' · ', $hint)];
        }

        $chosenSummary = $chosen === null ? null : ($summaries[$chosen] ?? throw ItemRejected::conflict('not_found', (string) __('agent.plan.problem.client_not_found')));
        $chosenView = $chosen === null ? null : $this->clients->view($run->member, $chosen);
        $new = is_array($client['new'] ?? null) ? $client['new'] : null;

        return [
            'date' => $date,
            'start' => $run->clock($start),
            'end' => $run->clock($start->addMinutes($spec->durationMin)),
            'duration_min' => $spec->durationMin,
            'services' => implode(' + ', array_map(static fn ($s): string => $s->name, $spec->services)),
            'price' => $spec->priceAmount,
            'alias' => $item->stringParam('alias'),
            'client' => $chosenSummary === null ? null : [
                'id' => $chosenSummary->id,
                'name' => $chosenSummary->displayName,
                'phone_tail' => AgentText::phoneTail($chosenSummary->phoneE164),
                'blacklisted' => $chosenView?->blockedAt !== null,
            ],
            'new_client' => $new === null ? null : [
                'name' => (string) ($new['name'] ?? ''),
                'phone_tail' => AgentText::phoneTail(is_string($new['phone'] ?? null) ? $new['phone'] : null),
            ],
            'options' => ['client' => $options],
        ];
    }

    public function apply(PlanRun $run, PlanItem $item, array $preview): ItemOutcome
    {
        $client = (array) $item->param('client');
        $candidates = array_values(array_map('strval', (array) ($client['candidates'] ?? [])));
        $chosen = $this->chosen($item);
        // Слот перевіряємо й без вибору клієнтки (з першою кандидаткою): «15:00 зайнято» видно одразу.
        $clientId = $chosen ?? ($candidates[0] ?? null);
        $new = is_array($client['new'] ?? null) ? $client['new'] : null;
        $start = self::moment($item->param('start')) ?? throw ItemRejected::conflict('invalid', (string) __('agent.plan.problem.invalid_time'));
        $warnings = [];

        if ($clientId === null && $new === null) {
            throw new ItemRejected(ItemValidation::NeedsInput, 'choose_client', (string) __('agent.plan.problem.choose_client'));
        }

        if (($preview['client']['blacklisted'] ?? false) === true) {
            $warnings[] = ['code' => 'blacklisted', 'text' => (string) __('agent.plan.warning.blacklisted')];
        }

        if ($clientId !== null && ($sameDay = $this->sameDay($run, $clientId, $start, $item->stringParam('replaces'))) !== null) {
            $warnings[] = ['code' => 'same_day', 'text' => (string) __('agent.plan.warning.same_day', ['time' => $run->clock($sameDay->startsAt)])];
        }

        $booking = fn (bool $outside): StaffBooking => new StaffBooking(
            staffId: (string) $item->stringParam('staff_id'),
            serviceId: (string) $item->stringParam('service_id'),
            addonIds: array_values(array_map('strval', (array) $item->param('addon_ids'))),
            start: $start,
            clientId: $new === null ? $clientId : null,
            clientName: $new === null ? null : (string) ($new['name'] ?? ''),
            clientPhoneE164: $new === null ? null : (is_string($new['phone'] ?? null) ? $new['phone'] : null),
            outsideHoursConfirmed: $outside,
            notifyClient: false,
            staffNote: $item->stringParam('note'),
        );

        try {
            try {
                $created = $this->attempt($run, fn (): CreatedAppointment => $this->create->handle($run->db, $run->tenantId(), $booking(false), $run->actor(), AppointmentSource::StaffVoice));
            } catch (OutsideWorkingHours) {
                // Поза графіком — лише з явною згодою майстра (арх. 6.1): картка показує попередження, підтвердження — згода.
                $created = $this->attempt($run, fn (): CreatedAppointment => $this->create->handle($run->db, $run->tenantId(), $booking(true), $run->actor(), AppointmentSource::StaffVoice));
                $warnings[] = ['code' => 'outside_hours', 'text' => (string) __('agent.plan.warning.outside_hours')];
            }
        } catch (Throwable $e) {
            $rejected = $this->rejection($run, $e);

            if ($rejected->problemCode === 'slot_taken') {
                $busy = $this->busy($run, (string) $item->stringParam('staff_id'), $start, (int) ($preview['duration_min'] ?? 0), $item->stringParam('replaces'));
                $text = $busy === '' ? $rejected->text : (string) __('agent.plan.problem.slot_busy', ['time' => $run->clock($start), 'busy' => $busy]);

                throw ItemRejected::conflict('slot_taken', $text, $rejected->alternatives);
            }

            throw $rejected;
        }

        $needs = $chosen === null && $new === null ? ['code' => 'choose_client', 'text' => (string) __('agent.plan.problem.choose_client')] : null;

        if (! $run->dryRun && $chosen !== null && $candidates !== [] && ($alias = $item->stringParam('alias')) !== null) {
            $this->remember->handle($run->db, $run->tenantId(), $chosen, $alias);
        }

        return new ItemOutcome($warnings, $needs, ['appointment_id' => $created->id]);
    }

    public function blocks(PlanItem $item): array
    {
        $p = $item->preview();
        $alias = is_string($p['alias'] ?? null) ? $p['alias'] : null;
        $client = is_array($p['client'] ?? null) ? $p['client'] : null;
        $new = is_array($p['new_client'] ?? null) ? $p['new_client'] : null;
        $options = array_values(array_filter((array) ($item->options['client'] ?? []), 'is_array'));
        $blocks = [Blocks::header(match (true) {
            $client !== null => (string) __('agent.plan.book_header', ['name' => $client['name'].(is_string($client['phone_tail'] ?? null) ? ' ('.$client['phone_tail'].')' : '')]),
            $new !== null => (string) __('agent.plan.book_new_header', ['name' => $new['name']]),
            default => (string) __('agent.plan.book_header', ['name' => $alias === null ? __('agent.plan.client') : "«{$alias}»"]),
        })];
        $blocks[] = Blocks::lines([(string) __('agent.plan.book_line', [
            'date' => self::date(self::text($p, 'date'), true),
            'start' => self::text($p, 'start'),
            'end' => self::text($p, 'end'),
            'services' => self::text($p, 'services'),
            'price' => AgentText::money((int) ($p['price'] ?? 0)),
        ])]);

        if ($options !== []) {
            $label = match (true) {
                $client !== null && count($options) > 1 && $alias !== null => (string) __('agent.plan.choose_other', ['alias' => $alias, 'count' => count($options) - 1]),
                $alias !== null => (string) __('agent.plan.choose_which', ['alias' => $alias]),
                default => (string) __('agent.plan.choose_any'),
            };
            /** @var list<array{value: string, label: string, hint: string|null}> $options */
            $blocks[] = Blocks::choice('client', $label, $options, $client['id'] ?? null);
        }

        return [...$blocks, ...ItemCards::problem($item, 'start'), ...ItemCards::warnings($item)];
    }

    public function summary(PlanItem $item): string
    {
        $p = $item->preview();
        $name = $p['client']['name'] ?? $p['new_client']['name'] ?? $p['alias'] ?? __('agent.plan.client');

        return (string) __('agent.plan.book_summary', [
            'name' => is_string($name) ? $name : '',
            'date' => self::date(self::text($p, 'date')),
            'start' => self::text($p, 'start'),
            'end' => self::text($p, 'end'),
            'services' => self::text($p, 'services'),
        ]);
    }

    /** Обрана клієнтка: вибір майстра в картці або {id} пропозиції. */
    private function chosen(PlanItem $item): ?string
    {
        if ($item->selectedOption !== null) {
            return $item->selectedOption;
        }

        $client = (array) $item->param('client');

        return is_string($client['id'] ?? null) ? $client['id'] : null;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    private function attempt(PlanRun $run, Closure $fn): mixed
    {
        // Окрема точка збереження на спробу: відмова «поза графіком» не лишає нової клієнтки від першої спроби.
        $run->db->beginTransaction();

        try {
            $result = $fn();
            $run->db->commit();

            return $result;
        } catch (Throwable $e) {
            $run->db->rollBack();

            throw $e;
        }
    }

    private function sameDay(PlanRun $run, string $clientId, CarbonImmutable $start, ?string $replaces): ?AppointmentDigest
    {
        $range = LocalDateRange::fromStrings($run->localDate($start), $run->localDate($start));

        foreach ($this->appointments->digests($run->member, new AppointmentDigestQuery(
            from: $range->startsAt($run->timezone()),
            to: $range->endsAt($run->timezone()),
            clientId: $clientId,
            statuses: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
        )) as $digest) {
            if ($digest->id !== $replaces) {
                return $digest;
            }
        }

        return null;
    }

    /** «о 16:00 запис Марина К.» — записи, з якими перетинається бажаний час. */
    private function busy(PlanRun $run, string $staffId, CarbonImmutable $start, int $duration, ?string $replaces): string
    {
        $end = $start->addMinutes(max(1, $duration));
        $range = LocalDateRange::fromStrings($run->localDate($start), $run->localDate($start));
        $busy = [];

        foreach ($this->appointments->digests($run->member, new AppointmentDigestQuery(
            from: $range->startsAt($run->timezone()),
            to: $range->endsAt($run->timezone()),
            staffId: $staffId,
            statuses: [AppointmentStatus::Pending, AppointmentStatus::Confirmed],
        )) as $a) {
            $from = $a->startsAt->subMinutes($a->bufferBeforeMin);
            $to = $a->endsAt->addMinutes($a->bufferAfterMin);

            if ($a->id !== $replaces && $from->lessThan($end) && $to->greaterThan($start)) {
                $busy[] = (string) __('agent.card.conflict', ['time' => $run->clock($a->startsAt), 'client' => AgentText::shortName($a->clientName)]);
            }
        }

        return implode(', ', $busy);
    }
}
