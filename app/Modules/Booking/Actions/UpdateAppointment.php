<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\AppointmentChanges;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Support\AppointmentRows;
use App\Modules\Booking\Support\AppointmentSideEffects;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Support\VersionConflict;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Змінити запис за семантикою PATCH (PATCH /appointments/{id}, задача 1.2.5): нотатку майстра й фактичну суму
 * виконаного запису. Час, майстра й послуги змінює RescheduleAppointment, статус — дії переходів (арх. 4.6).
 *
 * Lock-и запису й рядок FOR UPDATE, версія має збігатися з If-Match (412). Фактична сума — лише для completed (422).
 * Нічого не змінилося — нічого не пишеться. Інакше version++, подія updated, action_log appointment.update (лише
 * змінені поля) і AppointmentChanged; календаря й вікон зміна не зачіпає, тож calendar_version не росте.
 */
#[Scoped]
final readonly class UpdateAppointment
{
    public function __construct(
        private AppointmentRows $rows,
        private TenantDirectory $tenants,
        private AppointmentSideEffects $effects,
    ) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws ValidationException
     * @throws VersionConflict
     */
    public function handle(Connection $db, string $tenantId, string $appointmentId, int $expectedVersion, AppointmentChanges $changes, AppointmentActor $actor): void
    {
        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $row = $this->rows->lock($db, $tenantId, $appointmentId, $timezone);

        if ($row->version !== $expectedVersion) {
            throw new VersionConflict('appointment', $expectedVersion, $row->version);
        }

        $before = ['staff_note' => $row->staffNote, 'final_price_amount' => $row->finalPriceAmount];
        $after = $before;

        if ($changes->staffNoteSet) {
            $after['staff_note'] = $changes->staffNote;
        }

        if ($changes->finalPriceSet && $changes->finalPriceAmount !== $row->finalPriceAmount) {
            if ($row->status !== AppointmentStatus::Completed) {
                throw ValidationException::withMessages(['final_price_amount' => __('appointments.final_price_not_completed')]);
            }

            $after['final_price_amount'] = $changes->finalPriceAmount;
        }

        $changed = array_keys(array_filter($after, static fn (mixed $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH));

        if ($changed === []) {
            return;
        }

        $db->table('appointments')->where('tenant_id', $tenantId)->where('id', $appointmentId)->update([
            ...array_intersect_key($after, array_flip($changed)),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        // Текст нотатки може містити ПД, тож у журнал іде лише те, чи вона є (як і для імен клієнтів, ActionLog).
        $logged = static fn (array $state): array => array_intersect_key(
            ['staff_note' => $state['staff_note'] !== null, 'final_price_amount' => $state['final_price_amount']],
            array_flip($changed),
        );

        $this->effects->changed(
            $db,
            $tenantId,
            $appointmentId,
            AppointmentEventType::Updated,
            'appointment.update',
            $actor,
            ['fields' => $changed],
            before: $logged($before),
            after: $logged($after),
            versionAfter: $row->version + 1,
            staffIds: [$row->staffId],
            dates: [$row->localDate($timezone)],
            affectsCalendar: false,
        );
    }
}
