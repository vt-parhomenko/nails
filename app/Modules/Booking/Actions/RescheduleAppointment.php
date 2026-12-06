<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Exceptions\OutsideWorkingHours;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Booking\Support\AppointmentRow;
use App\Modules\Booking\Support\AppointmentRows;
use App\Modules\Booking\Support\AppointmentSideEffects;
use App\Modules\Booking\Support\ManageCode;
use App\Modules\Booking\Support\SlotAlternatives;
use App\Modules\Booking\Support\SlotRejection;
use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Scheduling\Contracts\Availability;
use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Contracts\BookingTargets;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\ServiceSpec;
use App\Modules\Scheduling\Enums\Audience;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Enums\SelectionField;
use App\Modules\Scheduling\Exceptions\InvalidSelection;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Support\VersionConflict;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Перенесення запису (POST /appointments/{id}/reschedule; /b/{code}/reschedule і Mini App — 1.3.3, етап 2; арх. 4.6,
 * 6.2, 6.5): UPDATE того самого рядка, тож сам із собою запис не конфліктує.
 *
 * 1. Новий вибір (майстер чи послуги, лише STAFF) перевіряє BookingTargets — до lock-ів (422).
 * 2. Lock-и в єдиному порядку на старого й нового майстра × стару й нову дату (TenantLocks::forBooking), рядок
 *    FOR UPDATE; версія (If-Match) і статус: переносити можна лише pending і confirmed (інакше 422).
 * 3. STAFF: ядро запису — у робочому часі нового майстра, інакше лише з явним outside_hours (422). Тривалість, ціна,
 *    буфери й позиції — як були, а при зміні майстра чи послуг — як у нового вибору в цього майстра на нову дату.
 *    Статус не змінюється.
 *    CLIENT: лише запис, що ще не почався (інакше 422, як і скасування клієнтом); той самий майстер і вибір; новий
 *    час має бути серед вікон клієнта, порахованих рушієм без цього запису
 *    (exclude_appointment_id: свій запис не займає вікон і не тягне до себе ущільнення, арх. 6.2) — інакше 409 з
 *    альтернативами: slot_taken, якщо час перетинає інший запис, і slot_not_offered, якщо він вільний, але клієнту
 *    не пропонується (SlotRejection). Статус — за правилами нової дати: manual → pending (знову чекає підтвердження), auto → confirmed.
 * 4. UPDATE у SAVEPOINT: EXCLUDE (23P01) відхиляє перетин з іншими записами — 409 з альтернативами (без цього запису).
 * 5. appointment_events (rescheduled: старий і новий час та майстер), action_log (стан до й після), calendar_version++,
 *    AppointmentChanged для обох дат і майстрів. Той самий час і майстер без зміни вибору — нічого не пишеться.
 */
#[Scoped]
final readonly class RescheduleAppointment
{
    public function __construct(
        private AppointmentRows $rows,
        private TenantDirectory $tenants,
        private BookingTargets $targets,
        private Availability $availability,
        private BookingRules $rules,
        private SlotAlternatives $alternatives,
        private SlotRejection $rejection,
        private AppointmentSideEffects $effects,
    ) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidSelection
     * @throws InvalidStatusTransition
     * @throws OutsideWorkingHours
     * @throws SlotUnavailable
     * @throws TimeNotOffered
     * @throws ValidationException
     * @throws VersionConflict
     */
    public function handle(Connection $db, string $tenantId, string $appointmentId, AppointmentReschedule $data, AppointmentActor $actor): void
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $isClient = $data->audience === Audience::Client;
        $now = CarbonImmutable::now();
        $start = $data->start->setTimezone('UTC');
        $date = $start->setTimezone($timezone)->toDateString();

        if ($isClient && ($data->staffId !== null || $data->serviceId !== null)) {
            throw new LogicException('A client reschedules only the time of the appointment.');
        }

        $peek = $this->rows->find($db, $tenantId, $appointmentId) ?? throw new AppointmentNotFound;
        $staffId = $data->staffId ?? $peek->staffId;
        $changesSelection = $data->serviceId !== null || $staffId !== $peek->staffId;
        [$serviceId, $addonIds] = $data->serviceId !== null
            ? [$data->serviceId, $data->addonIds ?? []]
            : $this->rows->selection($db, $tenantId, $appointmentId);

        if (! $isClient) {
            CreateAppointment::assertStaffWindow($start, $now, $timezone);
        }

        if ($changesSelection) {
            $this->targets->resolve(Audience::Staff, $serviceId, $addonIds, $staffId, $date, $date);
        }

        $row = $this->rows->lock($db, $tenantId, $appointmentId, $timezone, [$staffId], [$date]);

        if ($data->expectedVersion !== null && $row->version !== $data->expectedVersion) {
            throw new VersionConflict('appointment', $data->expectedVersion, $row->version);
        }

        if (! $row->status->occupiesSlot()) {
            throw new InvalidStatusTransition($row->status);
        }

        if ($isClient && ! $row->startsAt->greaterThan($now)) {
            // Запис, що вже почався, клієнт не переносить: лише майстер (як і скасування, CancelAppointment).
            throw new InvalidStatusTransition($row->status, 'appointments.client_change_after_start');
        }

        if ($row->staffId !== $peek->staffId) {
            throw new ConcurrentAppointmentChange;
        }

        $query = new AvailabilityQuery(
            staffId: $staffId,
            serviceId: $serviceId,
            from: $date,
            to: $date,
            audience: $data->audience,
            now: $now,
            addonIds: $addonIds,
            excludeAppointmentId: $appointmentId,
        );

        $spec = $changesSelection
            ? ($this->availability->serviceSpec($query) ?? throw new InvalidSelection(SelectionField::Staff, __('booking.staff_does_not_perform')))
            : null;
        $durationMin = $spec->durationMin ?? $row->totalDurationMin;

        if (! $changesSelection && $start->getTimestamp() === $row->startsAt->getTimestamp()) {
            return;
        }

        if ($isClient) {
            $slot = ($this->availability->slots($query)[0] ?? null)?->slotAt($start);

            if ($slot === null || ! in_array($row->staffId, $slot->staffIds(), true)) {
                // Займатиме те саме, що й зараз: тривалість і буфери запису не змінюються.
                $own = new ServiceSpec($row->totalDurationMin, $row->bufferBeforeMin, $row->bufferAfterMin, $row->totalPriceAmount);

                throw $this->rejection->forClient($query, [$row->staffId => $own], $start, $timezone);
            }

            $outsideHours = false;
            $status = $this->rules->confirmationMode($date) === ConfirmationMode::Auto ? AppointmentStatus::Confirmed : AppointmentStatus::Pending;
        } else {
            $outsideHours = ! $this->availability->withinWorkingHours($staffId, $start, $durationMin);

            if ($outsideHours && ! $data->outsideHoursConfirmed) {
                throw new OutsideWorkingHours;
            }

            $status = $row->status;
        }

        $end = $start->addMinutes($durationMin);

        if (! $this->update($db, $tenantId, $row, $staffId, $start, $end, $spec, $status, $outsideHours)) {
            throw new SlotUnavailable($this->alternatives->nearest($query, $start, $timezone));
        }

        $before = $row->state();
        $after = [
            ...$before,
            'status' => $status->value,
            'staff_id' => $staffId,
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'buffer_before_min' => $spec->bufferBeforeMin ?? $row->bufferBeforeMin,
            'buffer_after_min' => $spec->bufferAfterMin ?? $row->bufferAfterMin,
            'total_duration_min' => $durationMin,
            'total_price_amount' => $spec->priceAmount ?? $row->totalPriceAmount,
            'outside_hours' => $outsideHours,
        ];

        if ($spec !== null) {
            $after['service_id'] = $serviceId;
            $after['addon_ids'] = array_map(static fn (ServiceDetails $s): string => $s->id, array_slice($spec->services, 1));
        }

        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => ! array_key_exists($key, $before) || $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));

        $this->effects->changed(
            $db,
            $tenantId,
            $appointmentId,
            AppointmentEventType::Rescheduled,
            'appointment.reschedule',
            $actor,
            [
                'from' => $row->startsAt->toIso8601String(),
                'to' => $start->toIso8601String(),
                'staff_from' => $row->staffId,
                'staff_to' => $staffId,
                'notify_client' => $data->notifyClient,
            ],
            before: array_intersect_key($before, array_flip($changed)),
            after: [...array_intersect_key($after, array_flip($changed)), 'notify_client' => $data->notifyClient],
            versionAfter: $row->version + 1,
            staffIds: [$row->staffId, $staffId],
            dates: [$row->localDate($timezone), $date],
        );
    }

    /**
     * UPDATE рядка (і позицій, якщо вибір змінився) у точці збереження. false — EXCLUDE відхилив перетин (23P01) чи
     * стався дедлок (40P01): точку відкочено, транзакція робоча для альтернатив.
     */
    private function update(
        Connection $db,
        string $tenantId,
        AppointmentRow $row,
        string $staffId,
        CarbonImmutable $start,
        CarbonImmutable $end,
        ?ServiceSpec $spec,
        AppointmentStatus $status,
        bool $outsideHours,
    ): bool {
        $columns = [
            'staff_id' => $staffId,
            'starts_at' => AppointmentRows::moment($start),
            'ends_at' => AppointmentRows::moment($end),
            'status' => $status->value,
            'outside_hours' => $outsideHours,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ];

        if ($row->hasManageCode) {
            $columns['manage_code_expires_at'] = AppointmentRows::moment($end->addDays(ManageCode::VALID_DAYS_AFTER_VISIT));
        }

        if ($status !== $row->status) {
            $columns['confirmed_at'] = $status === AppointmentStatus::Confirmed ? $db->raw('now()') : null;
        }

        if ($spec !== null) {
            $columns += [
                'buffer_before_min' => $spec->bufferBeforeMin,
                'buffer_after_min' => $spec->bufferAfterMin,
                'total_duration_min' => $spec->durationMin,
                'total_price_amount' => $spec->priceAmount,
            ];
        }

        $db->statement('savepoint reschedule_appointment');

        try {
            $db->table('appointments')->where('tenant_id', $tenantId)->where('id', $row->id)->update($columns);

            if ($spec !== null) {
                $db->table('appointment_items')->where('tenant_id', $tenantId)->where('appointment_id', $row->id)->delete();
                CreateAppointment::insertItems($db, $tenantId, $row->id, $spec);
            }

            $db->statement('release savepoint reschedule_appointment');
        } catch (QueryException $e) {
            if (! in_array((string) $e->getCode(), ['23P01', '40P01'], true)) {
                throw $e;
            }

            $db->statement('rollback to savepoint reschedule_appointment');

            return false;
        }

        return true;
    }
}
