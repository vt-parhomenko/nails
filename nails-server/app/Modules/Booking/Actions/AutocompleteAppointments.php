<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Support\AppointmentRows;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use LogicException;

/**
 * Автозавершення (appointments:autocomplete, арх. 9.5): confirmed → completed через COMPLETE_AFTER_HOURS год після
 * кінця запису, від актора system, з фактичною сумою = сумою запису. Кожен запис — та сама CompleteAppointment, тож
 * журнали, version++ і calendar_version++ — як у ручного завершення.
 *
 * Кандидатів дає планувальник (appointments_to_autocomplete()); тут вони перевіряються ще раз у транзакції тенанта:
 * запис, який тим часом скасували, перенесли чи завершили вручну, пропускається.
 *
 * Пакет — одна транзакція з кількома змінами, тож усі advisory-lock пакета (майстри × дати, TenantLocks::forBooking)
 * беруться одразу, до першої зміни: інакше пакет тримав би рядок tenants (calendar_version++ після першого запису) і
 * чекав на lock майстер-дня, який тримає звичайний запис, що сам чекає на рядок tenants, — дедлок. Дедлок на самих
 * lock-ах (40P01) відкочує лише їхню точку збереження: пакет нічого не завершує, наступний запуск спробує знову.
 */
#[Scoped]
final readonly class AutocompleteAppointments
{
    /** Через скільки годин після кінця запис завершується сам (арх. 9.5). */
    public const int COMPLETE_AFTER_HOURS = 12;

    public function __construct(
        private CompleteAppointment $complete,
        private TenantLocks $locks,
        private TenantDirectory $tenants,
    ) {}

    /**
     * @param  list<string>  $appointmentIds
     * @return int скільки записів завершено
     */
    public function handle(Connection $db, string $tenantId, array $appointmentIds, CarbonImmutable $now): int
    {
        if ($appointmentIds === []) {
            return 0;
        }

        $timezone = $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
        $due = $db->table('appointments')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $appointmentIds)
            ->where('status', AppointmentStatus::Confirmed->value)
            ->where('ends_at', '<=', AppointmentRows::moment($now->subHours(self::COMPLETE_AFTER_HOURS)))
            ->orderBy('staff_id')
            ->orderBy('starts_at')
            ->get(['id', 'staff_id', $db->raw('extract(epoch from starts_at)::bigint as starts_epoch')]);

        if ($due->isEmpty()) {
            return 0;
        }

        $staffIds = [];
        $dates = [];

        foreach ($due as $row) {
            $staffIds[] = (string) $row->staff_id;
            $dates[] = CarbonImmutable::createFromTimestampUTC((int) $row->starts_epoch)->setTimezone($timezone)->toDateString();
        }

        if (! $this->lockAll($db, $staffIds, $dates)) {
            return 0;
        }

        $completed = 0;

        foreach ($due as $row) {
            try {
                $this->complete->handle($db, $tenantId, (string) $row->id, AppointmentActor::system(), automatic: true);
                $completed++;
            } catch (AppointmentNotFound|InvalidStatusTransition|ConcurrentAppointmentChange) {
                // Запис щойно змінили — автозавершення його не стосується.
            }
        }

        return $completed;
    }

    /**
     * @param  list<string>  $staffIds
     * @param  list<string>  $dates
     */
    private function lockAll(Connection $db, array $staffIds, array $dates): bool
    {
        $db->statement('savepoint autocomplete_locks');

        try {
            $this->locks->forBooking($db, $staffIds, $dates);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '40P01') {
                throw $e;
            }

            $db->statement('rollback to savepoint autocomplete_locks');

            return false;
        }

        $db->statement('release savepoint autocomplete_locks');

        return true;
    }
}
