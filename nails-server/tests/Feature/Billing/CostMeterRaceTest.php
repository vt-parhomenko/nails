<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Concurrency\ParallelRequests;

/*
 * Гонка платних викликів (арх. 8.9, задача 1.5.1, критерій «паралельні виклики перевищують ліміт щонайбільше на суму
 * est викликів у польоті»): кілька окремих процесів PHP — кожен зі своїм з'єднанням з PostgreSQL — одночасно роблять
 * CostMeter::meter() з паузою між перевіркою й фактом, поки ліміт не відмовить. Резервів немає, тож у кожного воркера
 * в польоті щонайбільше один виклик: перевищення ≤ (воркери − 1) × est (останній дозволений виклик бачив spent ≤ ліміт − est,
 * після нього списуються лише виклики, що вже були в польоті). Справжній час і закомічені дані (Seed через мігратор).
 */

const RACE_WORKERS = 6;
const RACE_ESTIMATE = 50_000;

function runCostMeterWorkers(string $tenant, string $kind): array
{
    $barrier = random_int(1_000_000, 9_000_000);
    $lock = DB::connection('pgsql_migrator');
    $lock->select('select pg_advisory_lock(?)', [$barrier]);
    $root = dirname(__DIR__, 3);
    $env = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'LOG_CHANNEL' => 'null',
        'MAIL_MAILER' => 'array',
    ];

    $processes = [];

    try {
        foreach (range(1, RACE_WORKERS) as $worker) {
            $process = new Process([PHP_BINARY, $root.'/tests/Support/Concurrency/cost-meter.php', json_encode([
                'tenant' => $tenant,
                'worker' => $worker,
                'barrier' => $barrier,
                'kind' => $kind,
                'estimate' => RACE_ESTIMATE,
                'cost' => RACE_ESTIMATE,
                'pause_ms' => 150,
                'max_calls' => 100,
            ], JSON_THROW_ON_ERROR)], $root, $env, timeout: 120);
            $process->start();
            $processes[] = $process;
        }

        // Усі воркери стоять на бар'єрі — відпускаємо разом.
        ParallelRequests::waitUntil(
            fn (): bool => (int) $lock->scalar(
                "select count(*) from pg_locks where locktype = 'advisory' and not granted
                   and database = (select oid from pg_database where datname = current_database())
                   and ((classid::bigint << 32) | objid::bigint) = ?",
                [$barrier],
            ) >= RACE_WORKERS,
            'every worker waits at the barrier',
        );
    } finally {
        $lock->select('select pg_advisory_unlock(?)', [$barrier]);
    }

    return array_map(function (Process $process): array {
        $process->wait();

        if (! $process->isSuccessful()) {
            throw new RuntimeException("Cost meter worker failed:\n".$process->getErrorOutput().$process->getOutput());
        }

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }, $processes);
}

beforeEach(function () {
    CarbonImmutable::setTestNow();
    $this->tenant = MasterApi::member('owner')['tenant'];
});

it('overspends the monthly credits at most by the estimates of the calls in flight', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');
    $granted = 1_000_000;

    $results = runCostMeterWorkers($this->tenant, 'llm');
    $spent = Credits::balance($this->tenant)['spent'];
    $passed = array_sum(array_column($results, 'passed'));

    expect(array_column($results, 'refused'))->each->toBeTrue()
        // Виклики справді йшли паралельно: дозволи отримали кілька воркерів.
        ->and(count(array_filter(array_column($results, 'passed'))))->toBeGreaterThan(1)
        ->and($spent)->toBe($passed * RACE_ESTIMATE)
        ->and($spent)->toBeLessThanOrEqual($granted + (RACE_WORKERS - 1) * RACE_ESTIMATE)
        // Контроль: ліміт справді вичерпано, а не відмовлено раніше.
        ->and($spent)->toBeGreaterThan($granted - RACE_ESTIMATE)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->count())->toBe($passed)
        ->and((int) DB::connection('pgsql_migrator')->table('credit_ledger')->where('tenant_id', $this->tenant)->where('entry_type', 'usage')->sum('credits'))->toBe(-$spent);
});

it('overspends the daily AI limit at most by the estimates of the calls in flight', function () {
    Credits::allowance($this->tenant, monthlyUsd: '100', dailyAiUsd: '0.5');
    $cap = 500_000;

    $results = runCostMeterWorkers($this->tenant, 'stt');
    $daily = Credits::daily($this->tenant, CarbonImmutable::now('Europe/Kyiv')->toDateString())['ai'];

    expect(array_column($results, 'refused'))->each->toBeTrue()
        ->and($daily)->toBe(array_sum(array_column($results, 'passed')) * RACE_ESTIMATE)
        ->and($daily)->toBeLessThanOrEqual($cap + (RACE_WORKERS - 1) * RACE_ESTIMATE)
        ->and($daily)->toBeGreaterThan($cap - RACE_ESTIMATE)
        ->and(Credits::daily($this->tenant, CarbonImmutable::now('Europe/Kyiv')->toDateString())['alerted'])->toBeTrue();
});
