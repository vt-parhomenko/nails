<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Scheduling\Exceptions\ScheduleExceptionNotFound;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Illuminate\Database\Connection;
use LogicException;
use stdClass;

/**
 * Спільні кроки Actions розкладу: перевірка майстра, блокування рядка винятку, інтервали з БД і в БД, знімки для
 * журналу змін. Працює на з'єднанні й у транзакції викликача (TenantDb::run або транзакція запиту).
 */
final readonly class ScheduleRows
{
    public function __construct(private TenantDirectory $tenants) {}

    /**
     * Часовий пояс тенанта; майстра перевіряє викликач (живий запис staff поточного тенанта), тут — лише захист від
     * помилки програміста.
     */
    public function timezoneFor(string $tenantId, string $staffId): string
    {
        if ($this->tenants->staffMember($staffId) === null) {
            throw new LogicException('The staff member is not visible in the current tenant.');
        }

        return $this->tenants->timezone($tenantId) ?? throw new LogicException('The tenant is not visible.');
    }

    /**
     * Рядок винятку майстра під FOR UPDATE.
     *
     * @throws ScheduleExceptionNotFound
     */
    public static function lockException(Connection $db, string $tenantId, string $staffId, string $exceptionId): stdClass
    {
        $row = $db->table('schedule_exceptions')
            ->where('tenant_id', $tenantId)
            ->where('staff_id', $staffId)
            ->where('id', $exceptionId)
            ->lockForUpdate()
            ->first();

        return $row instanceof stdClass ? $row : throw new ScheduleExceptionNotFound($exceptionId);
    }

    /**
     * Інтервали рядків-власників (шаблонів чи винятків), згруповані за власником, у канонічному порядку.
     *
     * @param  'schedule_template_intervals'|'schedule_exception_intervals'  $table
     * @param  list<string>  $ownerIds
     * @return array<string, list<ScheduleInterval>>
     */
    public static function intervals(Connection $db, string $table, string $ownerColumn, array $ownerIds): array
    {
        if ($ownerIds === []) {
            return [];
        }

        $grouped = array_fill_keys($ownerIds, []);

        foreach ($db->table($table)->whereIn($ownerColumn, $ownerIds)->get() as $row) {
            $grouped[(string) $row->{$ownerColumn}][] = ScheduleInterval::fromRow(
                $row->weekday === null ? null : (int) $row->weekday,
                (string) $row->start_time,
                (string) $row->end_time,
                IntervalKind::from((string) $row->kind),
            );
        }

        return array_map(ScheduleInterval::sorted(...), $grouped);
    }

    /**
     * @param  'schedule_template_intervals'|'schedule_exception_intervals'  $table
     * @param  list<ScheduleInterval>  $intervals
     */
    public static function insertIntervals(Connection $db, string $table, string $ownerColumn, string $tenantId, string $ownerId, array $intervals): void
    {
        if ($intervals === []) {
            return;
        }

        $db->table($table)->insert(array_map(static fn (ScheduleInterval $interval): array => [
            'tenant_id' => $tenantId,
            $ownerColumn => $ownerId,
            'weekday' => $interval->weekday,
            'start_time' => $interval->start,
            'end_time' => $interval->end,
            'kind' => $interval->kind->value,
        ], $intervals));
    }

    /**
     * @param  list<ScheduleInterval>  $intervals
     * @return list<array{weekday: int|null, start: string, end: string, kind: string}>
     */
    public static function intervalsState(array $intervals): array
    {
        return array_map(static fn (ScheduleInterval $i): array => $i->toArray(), ScheduleInterval::sorted($intervals));
    }

    /**
     * Знімок винятку для журналу змін.
     *
     * @param  list<ScheduleInterval>  $intervals
     * @return array<string, mixed>
     */
    public static function exceptionState(stdClass $row, array $intervals): array
    {
        return [
            'staff_id' => (string) $row->staff_id,
            'date_from' => substr((string) $row->date_from, 0, 10),
            'date_to' => substr((string) $row->date_to, 0, 10),
            'mode' => (string) $row->mode,
            'note' => $row->note === null ? null : (string) $row->note,
            'source' => (string) $row->source,
            'intervals' => self::intervalsState($intervals),
        ];
    }
}
