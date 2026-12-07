<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Catalog\Enums\ServiceKind;
use App\Platform\Tenancy\TenantLocks;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use stdClass;

/**
 * Рядок запису для Actions зміни (арх. 4.6, 6.5): читання й блокування в єдиному порядку.
 *
 * Будь-яка зміна запису бере ті самі advisory-lock, що й запис на слот (TenantLocks::forBooking: спільні rules і
 * schedule, ексклюзивний майстер-день), а вже потім рядок FOR UPDATE. Тож зміни одного запису серіалізуються між
 * собою, з новими записами на той самий майстер-день і зі змінами розкладу й правил, а дедлоку з записом на слот
 * немає: порядок той самий. Майстра й дату для ключів беремо з рядка до блокування; якщо його тим часом перенесли,
 * блокуємо ще й нові ключі (у точці збереження: дедлок дає ConcurrentAppointmentChange, а не 500).
 */
#[Scoped]
final readonly class AppointmentRows
{
    /** Колонки рядка запису для змін; моменти — epoch-секунди (не залежать від поясу сесії PostgreSQL). */
    private const string COLUMNS = 'id, staff_id, client_id, status, source, extract(epoch from starts_at)::bigint as starts_epoch, '
        .'extract(epoch from ends_at)::bigint as ends_epoch, buffer_before_min, buffer_after_min, total_duration_min, '
        .'total_price_amount, final_price_amount, staff_note, outside_hours, manage_code_hash is not null as has_manage_code, '
        .'cancelled_by, cancel_reason, version';

    public function __construct(private TenantLocks $locks) {}

    /**
     * Заблокувати запис для зміни: advisory-lock майстра й дати запису (і, для перенесення, $extraStaffIds × $extraDates),
     * потім рядок FOR UPDATE.
     *
     * @param  list<string>  $extraStaffIds  інші майстри, яких зачіпає зміна (перенесення на іншого майстра)
     * @param  list<string>  $extraDates  інші локальні дати Y-m-d (перенесення на іншу дату)
     *
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     */
    public function lock(Connection $db, string $tenantId, string $appointmentId, string $timezone, array $extraStaffIds = [], array $extraDates = []): AppointmentRow
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $peek = $this->find($db, $tenantId, $appointmentId, forUpdate: false) ?? throw new AppointmentNotFound;
            $this->lockBooking($db, [$peek->staffId, ...$extraStaffIds], [$peek->localDate($timezone), ...$extraDates]);
            $row = $this->find($db, $tenantId, $appointmentId, forUpdate: true) ?? throw new AppointmentNotFound;

            if ($row->staffId === $peek->staffId && $row->localDate($timezone) === $peek->localDate($timezone)) {
                return $row;
            }
        }

        throw new ConcurrentAppointmentChange;
    }

    /**
     * Рядок без блокування (null — запису немає серед записів тенанта).
     */
    public function find(Connection $db, string $tenantId, string $appointmentId, bool $forUpdate = false): ?AppointmentRow
    {
        $row = $db->selectOne(
            'select '.self::COLUMNS.' from appointments where tenant_id = ? and id = ?'.($forUpdate ? ' for update' : ''),
            [$tenantId, $appointmentId],
        );

        return $row instanceof stdClass ? AppointmentRow::fromDatabase($row) : null;
    }

    /**
     * Вибір запису за позиціями (appointment_items): основна послуга чи комбо першою, далі додаткові.
     *
     * @return array{string, list<string>} [service_id, addon_ids]
     */
    public function selection(Connection $db, string $tenantId, string $appointmentId): array
    {
        $items = $db->table('appointment_items')
            ->where('tenant_id', $tenantId)
            ->where('appointment_id', $appointmentId)
            ->orderBy('position')
            ->get(['service_id', 'kind']);

        $main = '';
        $addons = [];

        foreach ($items as $item) {
            if ($item->kind === ServiceKind::Addon->value) {
                $addons[] = (string) $item->service_id;
            } elseif ($main === '') {
                $main = (string) $item->service_id;
            }
        }

        return [$main, $addons];
    }

    /**
     * @param  list<string>  $staffIds
     * @param  list<string>  $dates
     *
     * @throws ConcurrentAppointmentChange
     */
    private function lockBooking(Connection $db, array $staffIds, array $dates): void
    {
        $db->statement('savepoint appointment_locks');

        try {
            $this->locks->forBooking($db, $staffIds, $dates);
        } catch (QueryException $e) {
            if ((string) $e->getCode() !== '40P01') {
                throw $e;
            }

            $db->statement('rollback to savepoint appointment_locks');

            throw new ConcurrentAppointmentChange;
        }

        $db->statement('release savepoint appointment_locks');
    }

    /** Момент для запиту до БД: рядком зі зсувом, а не об'єктом Carbon (не залежить від поясу сесії). */
    public static function moment(CarbonImmutable $moment): string
    {
        return $moment->setTimezone('UTC')->format('Y-m-d H:i:sP');
    }
}
