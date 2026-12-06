<?php

use App\Modules\Billing\Jobs\RolloverTenantCredits;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Період кредитів (арх. 8.9, 9.5, задача 1.5.1): календарний місяць за Києвом; credits:rollover щодня о 00:05 — 1 числа
 * залишок згорає (expiry) і нараховується новий обсяг (grant), ідемпотентно; розклад планувальника.
 */

afterEach(fn () => CarbonImmutable::setTestNow());

function scheduled(string $command): ScheduledEvent
{
    app(ConsoleKernel::class)->all();
    $events = array_values(array_filter(
        app(Schedule::class)->events(),
        fn (ScheduledEvent $event): bool => str_contains((string) $event->command, $command),
    ));

    expect($events)->toHaveCount(1);

    return $events[0];
}

it('schedules the credit tasks in Kyiv time on one server without overlapping', function (string $command, string $expression) {
    $event = scheduled($command);

    expect($event->expression)->toBe($expression)
        ->and($event->timezone)->toBe('Europe/Kyiv')
        ->and($event->onOneServer)->toBeTrue()
        ->and($event->withoutOverlapping)->toBeTrue();
})->with([
    ['credits:rollover', '5 0 * * *'],
    ['openrouter:sync-models', '0 4 * * *'],
    ['reports:usage-staff', '0 9 * * *'],
    ['fx:sync-nbu', '30 16 * * *'],
]);

it('expires the rest and grants the new allowance on the 1st, once', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', 'Europe/Kyiv'));
    $saving = MasterApi::member('owner')['tenant'];
    $spender = MasterApi::member('owner')['tenant'];
    Credits::allowance($saving, monthlyUsd: '10');
    Credits::allowance($spender, monthlyUsd: '1');
    Credits::use($saving, 2_500_000);
    Credits::use($spender, 1_200_000);
    // Новий місячний обсяг діє з наступного місяця.
    Credits::allowance($saving, monthlyUsd: '12');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 00:05', 'Europe/Kyiv'));
    $this->artisan('credits:rollover')->assertSuccessful();
    $this->artisan('credits:rollover')->assertSuccessful();

    expect(Credits::ledger($saving))->toBe([
        ['grant', 10_000_000, '2026-12-01'],
        ['usage', -2_500_000, '2026-12-01'],
        ['expiry', -7_500_000, '2026-12-01'],
        ['grant', 12_000_000, '2027-01-01'],
    ])->and(Credits::balance($saving))->toMatchArray(['period' => '2027-01-01', 'granted' => 12_000_000, 'spent' => 0])
        // Перевитрата не згорає й не переноситься: лише новий обсяг.
        ->and(Credits::ledger($spender))->toBe([
            ['grant', 1_000_000, '2026-12-01'],
            ['usage', -1_200_000, '2026-12-01'],
            ['grant', 1_000_000, '2027-01-01'],
        ])
        ->and(Credits::balance($spender))->toMatchArray(['period' => '2027-01-01', 'granted' => 1_000_000, 'spent' => 0]);
});

it('does nothing on other days and with the balance already in the period', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', 'Europe/Kyiv'));
    $tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($tenant, monthlyUsd: '10');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-31 23:59', 'Europe/Kyiv'));
    $this->artisan('credits:rollover')->assertSuccessful();

    expect(Credits::ledger($tenant))->toBe([['grant', 10_000_000, '2026-12-01']]);
});

it('catches up a missed run and skips the months without activity', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-05 12:00', 'Europe/Kyiv'));
    $tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($tenant, monthlyUsd: '2');

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-03 08:00', 'Europe/Kyiv'));
    $this->artisan('credits:rollover')->assertSuccessful();

    expect(Credits::ledger($tenant))->toBe([
        ['grant', 2_000_000, '2026-10-01'],
        ['expiry', -2_000_000, '2026-10-01'],
        ['grant', 2_000_000, '2026-12-01'],
    ]);
});

it('rolls over only the tenant of the job', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', 'Europe/Kyiv'));
    $a = MasterApi::member('owner')['tenant'];
    $b = MasterApi::member('owner')['tenant'];
    Credits::allowance($a);
    Credits::allowance($b);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 00:05', 'Europe/Kyiv'));
    dispatch_sync(new RolloverTenantCredits($a));

    expect(Credits::balance($a)['period'])->toBe('2027-01-01')
        ->and(Credits::balance($b)['period'])->toBe('2026-12-01')
        ->and(DB::connection('pgsql_migrator')->table('credit_ledger')->where('tenant_id', $b)->count())->toBe(1);
});

it('lists for the rollover only the tenants whose balance is in a past period', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-10 12:00', 'Europe/Kyiv'));
    $old = MasterApi::member('owner')['tenant'];
    Credits::allowance($old);
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 12:00', 'Europe/Kyiv'));
    $current = MasterApi::member('owner')['tenant'];
    Credits::allowance($current);

    $listed = array_column(DB::connection('pgsql')->select("select tenant_id from tenants_for_period_rollover('2026-12-01')"), 'tenant_id');

    expect($listed)->toBe([$old]);
});
