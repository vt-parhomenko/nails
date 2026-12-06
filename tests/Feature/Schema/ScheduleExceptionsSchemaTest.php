<?php

use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/*
 * Винятки розкладу (задача 1.2.2, арх. 4.4): schedule_exceptions і schedule_exception_intervals. Обмеження БД, які
 * тримають правила незалежно від коду: складені FK з tenant_id, період і час без переходу через опівніч, день тижня
 * або null, каскад інтервалів, RLS для nails_app.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function seedScheduleException(string $tenantId, string $staffId, array $attributes = []): string
{
    $id = (string) Str::uuid7();

    Seed::db()->table('schedule_exceptions')->insert(array_merge([
        'id' => $id,
        'tenant_id' => $tenantId,
        'staff_id' => $staffId,
        'date_from' => '2026-12-08',
        'date_to' => '2026-12-08',
        'mode' => 'day_off',
        'created_by_type' => 'staff',
    ], $attributes));

    return $id;
}

it('keeps exceptions and their intervals within one tenant through composite foreign keys', function () {
    $a = Seed::tenant();
    $b = Seed::tenant();
    $exception = seedScheduleException($a, Seed::staff($a));

    expect(Seed::sqlState(fn () => seedScheduleException($a, Seed::staff($b))))->toBe('23503')
        ->and(Seed::sqlState(fn () => Seed::db()->table('schedule_exception_intervals')->insert([
            'tenant_id' => $b, 'exception_id' => $exception, 'start_time' => '10:00', 'end_time' => '11:00',
        ])))->toBe('23503');
});

it('checks the period, the time order, the weekday, the note and the enums', function (array $exception, array $interval, ?string $state) {
    $tenant = Seed::tenant();

    expect(Seed::sqlState(function () use ($tenant, $exception, $interval) {
        $id = seedScheduleException($tenant, Seed::staff($tenant), $exception);
        Seed::db()->table('schedule_exception_intervals')->insert([
            'tenant_id' => $tenant, 'exception_id' => $id, 'start_time' => '10:00', 'end_time' => '18:00', ...$interval,
        ]);
    }))->toBe($state);
})->with([
    'ok: every day of the period' => [['mode' => 'replace', 'date_to' => '2026-12-12'], ['weekday' => null], null],
    'ok: to midnight' => [['mode' => 'add_work'], ['start_time' => '20:00', 'end_time' => '24:00'], null],
    'period reversed' => [['date_to' => '2026-12-07'], [], '23514'],
    'end before start' => [[], ['start_time' => '18:00', 'end_time' => '10:00'], '23514'],
    'weekday 0' => [[], ['weekday' => 0], '23514'],
    'unknown mode' => [['mode' => 'vacation'], [], '23514'],
    'unknown source' => [['source' => 'import'], [], '23514'],
    'unknown actor' => [['created_by_type' => 'robot'], [], '23514'],
    'unknown kind' => [[], ['kind' => 'lunch'], '23514'],
    'note too long' => [['note' => str_repeat('а', 201)], [], '23514'],
]);

it('deletes the intervals together with the exception', function () {
    $tenant = Seed::tenant();
    $exception = seedScheduleException($tenant, Seed::staff($tenant), ['mode' => 'add_break']);
    Seed::db()->table('schedule_exception_intervals')->insert([
        'tenant_id' => $tenant, 'exception_id' => $exception, 'start_time' => '14:00', 'end_time' => '15:00', 'kind' => 'break',
    ]);

    Seed::db()->table('schedule_exceptions')->where('id', $exception)->delete();

    expect(Seed::db()->table('schedule_exception_intervals')->count())->toBe(0);
});

it('hides and protects the exceptions of another tenant from nails_app', function () {
    $a = Seed::tenant();
    $b = Seed::tenant();
    $staffB = Seed::staff($b);
    $exception = seedScheduleException($b, $staffB);
    Seed::db()->table('schedule_exception_intervals')->insert([
        'tenant_id' => $b, 'exception_id' => $exception, 'start_time' => '10:00', 'end_time' => '11:00',
    ]);

    $result = app(TenantDb::class)->run($a, fn (Connection $db) => [
        'exceptions' => $db->table('schedule_exceptions')->count(),
        'intervals' => $db->table('schedule_exception_intervals')->count(),
        'updated' => $db->table('schedule_exceptions')->where('id', $exception)->update(['note' => 'x']),
        'deleted' => $db->table('schedule_exceptions')->where('id', $exception)->delete(),
    ]);

    expect($result)->toBe(['exceptions' => 0, 'intervals' => 0, 'updated' => 0, 'deleted' => 0])
        ->and(Seed::sqlState(fn () => app(TenantDb::class)->run($a, fn (Connection $db) => $db->table('schedule_exceptions')->insert([
            'tenant_id' => $b, 'staff_id' => $staffB, 'date_from' => '2026-12-08', 'date_to' => '2026-12-08',
            'mode' => 'day_off', 'created_by_type' => 'staff',
        ]))))->toBe('42501');
});
