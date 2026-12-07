<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Enums\IntervalKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Тижневий шаблон-заглушка нового майстра (арх. 4.4, 14.7): пн–пт 09:00–18:00 без перерв, діє з $validFrom
 * безстроково. Майстер замінює його новою версією шаблону (задача 1.2.2). Склад — припущення [П].
 */
final class CreateStubWeeklyTemplate
{
    /** ISO-дні тижня: 1 = понеділок … 7 = неділя. */
    public const array WEEKDAYS = [1, 2, 3, 4, 5];

    public const string START_TIME = '09:00:00';

    public const string END_TIME = '18:00:00';

    /**
     * @param  string  $validFrom  локальна дата тенанта, Y-m-d
     */
    public function handle(Connection $db, string $tenantId, string $staffId, string $validFrom): string
    {
        $templateId = (string) Str::uuid7();

        $db->table('schedule_templates')->insert([
            'id' => $templateId,
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'valid_from' => $validFrom,
            'valid_to' => null,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        $db->table('schedule_template_intervals')->insert(array_map(fn (int $weekday): array => [
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'template_id' => $templateId,
            'weekday' => $weekday,
            'start_time' => self::START_TIME,
            'end_time' => self::END_TIME,
            'kind' => IntervalKind::Work->value,
        ], self::WEEKDAYS));

        return $templateId;
    }
}
