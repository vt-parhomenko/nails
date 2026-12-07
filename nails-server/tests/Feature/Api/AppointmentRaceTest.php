<?php

use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Дії із записом конкурують із записом на той самий майстер-день (задача 1.2.5; арх. 6.5): перенесення, запис майстром
 * і скасування беруть ті самі advisory-lock у тому самому порядку, що й клієнтський запис, тож серіалізуються без
 * дедлоків і 500, а EXCLUDE не пропускає перетину. Запити — окремі процеси PHP (ParallelRequests) у реальному часі:
 * дата — найближчий вівторок щонайменше за два дні від сьогодні.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant();
    $this->owner = MasterApi::member('owner', tenantId: $this->a['tenant'], name: 'Власниця');
    $this->token = MasterApi::token($this->owner['user'], $this->a['tenant']);
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY)->toDateString();
    $this->client = Seed::client($this->a['tenant'], '+380679990011');
});

function raceAppointment(object $test, string $localStart): string
{
    $start = CarbonImmutable::parse("{$test->day} {$localStart}", PublicApi::TZ);
    $row = Seed::appointment($test->a['tenant'], $test->a['staff'], $test->client, $start->toIso8601String(), $start->addHour()->toIso8601String());
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($test->a['tenant'], $row['id'], $test->a['service']);

    return $row['id'];
}

/**
 * Тримає ключ майстер-дня, доки всі $requests не стануть на нього в чергу, потім відпускає: так запити справді
 * конкурують за той самий слот, а не проходять по черзі випадково.
 *
 * @param  list<array{method: string, uri: string, headers?: array<string, string>, body?: array<string, mixed>|null}>  $requests
 * @return list<array{status: int, headers: array<string, string|null>, body: mixed}>
 */
function raceOnDay(object $test, array $requests): array
{
    $dayKey = "{$test->a['tenant']}:{$test->a['staff']}:{$test->day}";
    $key = ParallelRequests::advisoryKey($dayKey);
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$dayKey]);

    try {
        return ParallelRequests::run($requests, function () use ($dayKey, $key, $requests) {
            ParallelRequests::waitUntil(
                fn () => count(array_filter(ParallelRequests::advisoryKeys(granted: false), fn (int $k) => $k === $key)) >= count($requests),
                'every request waits for the master-day lock',
            );
            DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$dayKey]);
        });
    } finally {
        DB::connection('pgsql_migrator')->select('select pg_advisory_unlock_all()');
    }
}

it('lets either a reschedule or a client booking take the same slot, never both and never 500', function () {
    $moved = raceAppointment($this, '12:00');

    [$reschedule, $booking] = raceOnDay($this, [
        [
            'method' => 'POST',
            'uri' => "/api/v1/appointments/{$moved}/reschedule",
            'headers' => ['Authorization' => "Bearer {$this->token}"],
            'body' => ['start' => CarbonImmutable::parse("{$this->day} 10:00", PublicApi::TZ)->toIso8601String()],
        ],
        [
            'method' => 'POST',
            'uri' => "/api/public/v1/{$this->a['slug']}/bookings",
            'headers' => [EnsureIdempotency::HEADER => PublicApi::key()],
            'body' => PublicApi::booking($this->a, "{$this->day} 10:00"),
        ],
    ]);

    $statuses = [$reschedule['status'], $booking['status']];
    sort($statuses);
    $winner = $reschedule['status'] === 200 ? 'reschedule' : 'booking';

    expect($statuses)->toBeIn([[200, 409], [201, 409]])
        ->and($winner === 'reschedule' ? $booking['body']['code'] : $reschedule['body']['code'])->toBe('slot_taken')
        ->and(Seed::db()->table('appointments')
            ->where('tenant_id', $this->a['tenant'])
            ->whereIn('status', ['pending', 'confirmed'])
            ->where('starts_at', CarbonImmutable::parse("{$this->day} 10:00", PublicApi::TZ)->toIso8601String())
            ->count())->toBe(1);
});

it('serializes a master booking with a cancellation of the overlapping appointment on the same day', function () {
    $cancelled = raceAppointment($this, '10:00');

    [$cancel, $create] = raceOnDay($this, [
        [
            'method' => 'POST',
            'uri' => "/api/v1/appointments/{$cancelled}/cancel",
            'headers' => ['Authorization' => "Bearer {$this->token}"],
            'body' => ['reason' => 'client_cancelled'],
        ],
        [
            'method' => 'POST',
            'uri' => '/api/v1/appointments',
            'headers' => ['Authorization' => "Bearer {$this->token}", EnsureIdempotency::HEADER => PublicApi::key()],
            'body' => [
                'client_id' => $this->client,
                'service_id' => $this->a['service'],
                'staff_id' => $this->a['staff'],
                'start' => CarbonImmutable::parse("{$this->day} 10:30", PublicApi::TZ)->toIso8601String(),
            ],
        ],
    ]);

    // Скасування проходить завжди; запис майстра — лише якщо скасування закомічено раніше (інакше 409, не 500).
    expect($cancel['status'])->toBe(200)
        ->and($create['status'])->toBeIn([201, 409])
        ->and(Seed::db()->table('appointments')->where('id', $cancelled)->value('status'))->toBe('cancelled')
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->whereIn('status', ['pending', 'confirmed'])->count())
        ->toBe($create['status'] === 201 ? 1 : 0);
});
