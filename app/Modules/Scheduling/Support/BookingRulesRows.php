<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Exceptions\BookingRulesPeriodNotFound;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use stdClass;

/**
 * Спільні кроки Actions правил запису: блокування рядків, знімки для журналу, перевірка періоду. Працює на з'єднанні
 * й у транзакції викликача під ексклюзивним key(tenant, 'rules') (TenantLocks::rulesExclusive()).
 */
final class BookingRulesRows
{
    /**
     * Рядок періоду під FOR UPDATE.
     *
     * @throws BookingRulesPeriodNotFound
     */
    public static function lockPeriod(Connection $db, string $tenantId, string $periodId): stdClass
    {
        $row = $db->table('booking_rules')
            ->where('tenant_id', $tenantId)
            ->where('id', $periodId)
            ->whereNotNull('date_from')
            ->lockForUpdate()
            ->first();

        return $row instanceof stdClass ? $row : throw new BookingRulesPeriodNotFound($periodId);
    }

    /**
     * Знімок періоду для журналу й порівняння: дати й поля правил (null — «як у загальних правилах»).
     *
     * @return array<string, int|bool|string|null>
     */
    public static function periodState(stdClass $row): array
    {
        return [
            'date_from' => substr((string) $row->date_from, 0, 10),
            'date_to' => $row->date_to === null ? null : substr((string) $row->date_to, 0, 10),
            ...BookingRuleFields::values($row, BookingRuleFields::PERIOD),
        ];
    }

    /**
     * Період після зміни: кінець не раніше початку, хоча б одне правило задано, жодного перетину з іншими періодами
     * (перевіряється під ексклюзивним lock правил, тож без гонок; EXCLUDE у БД — запобіжник).
     *
     * @param  array<string, int|bool|string|null>  $period  знімок як у periodState()
     *
     * @throws ValidationException
     */
    public static function assertPeriod(Connection $db, string $tenantId, array $period, ?string $exceptId = null): void
    {
        $from = (string) $period['date_from'];
        $to = $period['date_to'] === null ? null : (string) $period['date_to'];

        if ($to !== null && $to < $from) {
            throw ValidationException::withMessages(['date_to' => __('scheduling.date_to_before_from')]);
        }

        if (array_filter(array_intersect_key($period, array_flip(BookingRuleFields::PERIOD)), static fn ($v): bool => $v !== null) === []) {
            throw ValidationException::withMessages(['rules' => __('scheduling.period_without_rules')]);
        }

        $overlap = $db->table('booking_rules')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('date_from')
            ->when($exceptId !== null, fn ($q) => $q->where('id', '<>', $exceptId))
            ->whereRaw("daterange(date_from, date_to, '[]') && daterange(?::date, ?::date, '[]')", [$from, $to])
            ->orderBy('date_from')
            ->first(['date_from', 'date_to']);

        if ($overlap !== null) {
            throw ValidationException::withMessages(['date_from' => __('scheduling.period_overlap', [
                'from' => self::display((string) $overlap->date_from),
                'to' => $overlap->date_to === null ? __('scheduling.open_end') : self::display((string) $overlap->date_to),
            ])]);
        }
    }

    /** 'Y-m-d' → 'дд.мм.рррр' для повідомлень. */
    private static function display(string $date): string
    {
        [$year, $month, $day] = explode('-', substr($date, 0, 10));

        return "{$day}.{$month}.{$year}";
    }
}
