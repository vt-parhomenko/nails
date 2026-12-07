<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Ключі OpenRouter prod, nonprod і bench (задача 1.5.2, арх. 8.2): щоденні ліміти через Management API — ліміт prod лише
 * від денних лімітів AI тенантів; витрати nonprod і bench щодня в system_costs. Відповіді Management API — за
 * документацією (GET/PATCH /api/v1/keys/{hash}).
 */

beforeEach(function () {
    OpenRouterFake::swap();
    config([
        'ai.openrouter.management_key' => 'sk-or-v1-management',
        'ai.openrouter.keys.prod.hash' => 'hash-prod',
        'ai.openrouter.keys.nonprod.hash' => 'hash-nonprod',
        'ai.openrouter.keys.bench.hash' => 'hash-bench',
    ]);
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @return array<string, mixed> */
function keyData(string $hash, int|float $usage, int|float|null $limit = null): array
{
    return ['data' => [
        'hash' => $hash, 'label' => 'sk-or-v1-0e6...1c96', 'name' => $hash, 'disabled' => false, 'limit' => $limit, 'limit_remaining' => null,
        'limit_reset' => 'daily', 'usage' => $usage, 'usage_daily' => 0.5, 'usage_weekly' => $usage, 'usage_monthly' => $usage,
        'byok_usage' => 0, 'created_at' => '2026-12-01T10:00:00Z', 'updated_at' => '2026-12-01T10:00:00Z',
    ]];
}

it('sets the prod limit from the daily AI limits of active tenants and the others from the config', function () {
    Credits::allowance(MasterApi::member('owner')['tenant'], dailyAiUsd: '3');
    Credits::allowance(MasterApi::member('owner')['tenant'], dailyAiUsd: '2');
    $suspended = MasterApi::member('owner')['tenant'];
    Credits::allowance($suspended, dailyAiUsd: '100');
    DB::connection('pgsql_migrator')->table('tenants')->where('id', $suspended)->update(['status' => 'suspended']);
    Http::fake([OpenRouterFake::BASE.'/keys/*' => fn (Request $request) => Http::response(keyData(basename($request->url()), 0, $request['limit']))]);

    $this->artisan('openrouter:set-key-limits')
        ->expectsOutputToContain('Ключ prod: ліміт $7.50 на добу')
        ->expectsOutputToContain('Ключ nonprod: ліміт $5.00 на добу')
        ->expectsOutputToContain('Ключ bench: ліміт $2.00 на добу')
        ->assertSuccessful();

    $sent = Http::recorded()->mapWithKeys(fn (array $pair) => [basename($pair[0]->url()) => [$pair[0]->method(), $pair[0]->data(), $pair[0]->header('Authorization')[0]]]);

    expect($sent->all())->toBe([
        'hash-prod' => ['PATCH', ['limit' => 7.5, 'limit_reset' => 'daily'], 'Bearer sk-or-v1-management'],
        'hash-nonprod' => ['PATCH', ['limit' => 5.0, 'limit_reset' => 'daily'], 'Bearer sk-or-v1-management'],
        'hash-bench' => ['PATCH', ['limit' => 2.0, 'limit_reset' => 'daily'], 'Bearer sk-or-v1-management'],
    ]);
});

it('only prints the limits in a dry run and does nothing without the management key', function () {
    Http::fake();

    $this->artisan('openrouter:set-key-limits', ['--dry-run' => true])->expectsOutputToContain('Ключ prod: ліміт $1.00 на добу')->assertSuccessful();

    config(['ai.openrouter.management_key' => null]);

    $this->artisan('openrouter:set-key-limits')->expectsOutputToContain('OPENROUTER_MANAGEMENT_KEY не задано')->assertSuccessful();
    $this->artisan('openrouter:sync-key-usage')->expectsOutputToContain('OPENROUTER_MANAGEMENT_KEY не задано')->assertSuccessful();
    Http::assertNothingSent();
});

it('moves the daily spend of the nonprod and bench keys into system_costs', function () {
    $usage = ['hash-nonprod' => 10.25, 'hash-bench' => 1.5];
    Http::fake([OpenRouterFake::BASE.'/keys/*' => function (Request $request) use (&$usage) {
        return Http::response(keyData(basename($request->url()), $usage[basename($request->url())]));
    }]);
    $costs = fn () => DB::connection('pgsql_migrator')->table('system_costs')->orderBy('kind')->get(['kind', 'source_id', 'cost_micros'])
        ->map(fn ($row) => [$row->kind, $row->source_id, (int) $row->cost_micros])->all();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 09:00', 'Europe/Kyiv'));
    $this->artisan('openrouter:sync-key-usage')->expectsOutputToContain('Ключ nonprod: перший знімок ($10.250000 накопичено)')->assertSuccessful();
    expect($costs())->toBe([]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 09:00', 'Europe/Kyiv'));
    $usage = ['hash-nonprod' => 12.000001, 'hash-bench' => 1.75];
    $this->artisan('openrouter:sync-key-usage')->expectsOutputToContain('Ключ nonprod: витрачено з минулого знімка $1.750001')->assertSuccessful();

    // Повтор того самого дня нічого не додає й не з'їдає витрату наступного дня.
    $usage = ['hash-nonprod' => 13.0, 'hash-bench' => 2.0];
    $this->artisan('openrouter:sync-key-usage')->assertSuccessful();

    expect($costs())->toBe([
        ['nonprod', 'nonprod:2026-12-15', 1_750_001],
        ['stt_bench', 'bench:2026-12-15', 250_000],
    ]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 09:00', 'Europe/Kyiv'));
    $this->artisan('openrouter:sync-key-usage')->assertSuccessful();

    expect($costs())->toContain(['nonprod', 'nonprod:2026-12-16', 999_999], ['stt_bench', 'bench:2026-12-16', 250_000]);
});

it('fails on a Management API error and skips keys without a hash', function () {
    config(['ai.openrouter.keys.bench.hash' => null]);
    Http::fake([OpenRouterFake::BASE.'/keys/*' => OpenRouterFake::error(403, 'Management key does not have permission for this request')]);

    $this->artisan('openrouter:sync-key-usage')
        ->expectsOutputToContain('Ключ nonprod: OpenRouter відповів помилкою')
        ->expectsOutputToContain('Ключ bench: хеш не задано')
        ->assertFailed();
});
