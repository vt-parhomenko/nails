<?php

use App\Modules\Ai\Actions\StoreAiPayload;
use App\Modules\Ai\Events\CostReconciliationMismatch;
use App\Modules\Billing\Enums\CostStatus;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Нічна звірка (задача 1.5.2, арх. 8.9 кроки 5–6): оцінки OpenRouter без факту → /generation; витрата ключа prod з минулого
 * знімка проти usage_events — розбіжність понад допуск дає алерт власнику. Сирі запити LLM старші за 30 днів видаляються.
 */

beforeEach(function () {
    OpenRouterFake::swap();
    $this->tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($this->tenant);
});

it('finalizes estimated OpenRouter costs older than ten minutes from /generation', function () {
    Credits::use($this->tenant, 150, externalId: 'gen-old', status: CostStatus::Estimated);
    DB::connection('pgsql_migrator')->table('usage_events')->where('external_id', 'gen-old')->update(['created_at' => DB::raw("now() - interval '1 hour'")]);
    Credits::use($this->tenant, 150, externalId: 'gen-fresh', status: CostStatus::Estimated);
    Http::fake([
        OpenRouterFake::BASE.'/generation*' => Http::response(['data' => ['id' => 'gen-old', 'total_cost' => 0.00021, 'model' => 'anthropic/claude-haiku-5.5']]),
        OpenRouterFake::BASE.'/key' => Http::response(['data' => ['usage' => 25.5, 'usage_daily' => 0.2, 'limit' => null]]),
    ]);

    $this->artisan('ai:reconcile-costs')->expectsOutputToContain('тенантів 1')->assertSuccessful();

    $statuses = DB::connection('pgsql_migrator')->table('usage_events')->pluck('cost_status', 'external_id')->all();

    expect($statuses)->toEqualCanonicalizing(['gen-old' => 'final', 'gen-fresh' => 'estimated'])
        ->and(Credits::balance($this->tenant)['spent'])->toBe(210 + 150);
    Http::assertSent(fn ($request) => str_contains($request->url(), '/generation?id=gen-old'));
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'gen-fresh'));
});

it('alerts the system owner when the prod key spent more than usage_events recorded', function () {
    Event::fake([CostReconciliationMismatch::class]);
    $usage = 25.0;
    Http::fake([OpenRouterFake::BASE.'/key' => function () use (&$usage) {
        return Http::response(['data' => ['usage' => $usage, 'usage_daily' => 0.1, 'limit' => null]]);
    }]);

    // Моменти в БД — з точністю до секунди (округлення вгору): знімки й факти разом відсуваємо в минуле, щоб межі
    // проміжку не впали на ту саму секунду.
    $rewind = function (): void {
        DB::connection('pgsql_migrator')->table('ai_key_usage_snapshots')->update(['observed_at' => DB::raw("observed_at - interval '1 minute'")]);
        DB::connection('pgsql_migrator')->table('usage_events')->update(['created_at' => DB::raw("created_at - interval '1 minute'")]);
    };

    $this->artisan('ai:reconcile-costs')->expectsOutputToContain('Перший знімок ключа prod')->assertSuccessful();
    $rewind();

    Credits::use($this->tenant, 400_000, externalId: 'gen-a');
    $rewind();
    $usage = 25.42; // +$0.42 при записаних $0.40 — у межах допуску ($0.05)
    $this->artisan('ai:reconcile-costs')->expectsOutputToContain('OpenRouter $0.420000, usage_events $0.400000')->assertSuccessful();
    $rewind();
    Event::assertNotDispatched(CostReconciliationMismatch::class);

    Credits::use($this->tenant, 100_000, externalId: 'gen-b');
    $rewind();
    $usage = 26.42; // +$1.00 при записаних $0.10
    $this->artisan('ai:reconcile-costs')->expectsOutputToContain('OpenRouter $1.000000, usage_events $0.100000')->assertSuccessful();

    Event::assertDispatched(CostReconciliationMismatch::class, fn (CostReconciliationMismatch $e) => $e->openRouterMicros === 1_000_000 && $e->recordedMicros === 100_000);
});

it('does not compare outside production', function () {
    config(['ai.openrouter.key_name' => 'nonprod']);
    Http::fake();

    $this->artisan('ai:reconcile-costs')->assertSuccessful();

    Http::assertNothingSent();
    expect(DB::connection('pgsql_migrator')->table('ai_key_usage_snapshots')->count())->toBe(0);
});

it('deletes expired raw LLM payloads of all tenants', function () {
    $fresh = Credits::use($this->tenant, 10, externalId: 'gen-1')->usageEventId;
    $expired = Credits::use($this->tenant, 10, externalId: 'gen-2')->usageEventId;
    $db = DB::connection('pgsql_migrator');

    foreach ([[$fresh, '+ interval \'1 day\''], [$expired, '- interval \'1 minute\'']] as [$id, $shift]) {
        $db->table('ai_payloads')->insert([
            'usage_event_id' => $id, 'tenant_id' => $this->tenant, 'request' => '{}', 'response' => '{}',
            'created_at' => $db->raw("now() - interval '31 days'"), 'expires_at' => $db->raw("now() {$shift}"),
        ]);
    }

    $this->artisan('ai:prune-payloads')->expectsOutputToContain('Видалено прострочених сирих запитів LLM: 1')->assertSuccessful();

    expect($db->table('ai_payloads')->pluck('usage_event_id')->all())->toBe([$fresh]);
});

it('stores no payload twice and keeps them out of reach of other tenants', function () {
    $other = MasterApi::member('owner')['tenant'];
    $event = Credits::use($this->tenant, 10, externalId: 'gen-'.Str::random(8))->usageEventId;
    $store = app(StoreAiPayload::class);
    $tenantDb = app(TenantDb::class);

    $tenantDb->run($this->tenant, fn ($db) => $store->handle($db, $this->tenant, $event, ['a' => 1], ['b' => 2], CarbonImmutable::now()));
    $tenantDb->run($this->tenant, fn ($db) => $store->handle($db, $this->tenant, $event, ['a' => 3], ['b' => 4], CarbonImmutable::now()));

    expect($tenantDb->run($this->tenant, fn ($db) => $db->table('ai_payloads')->count()))->toBe(1)
        ->and($tenantDb->run($other, fn ($db) => $db->table('ai_payloads')->count()))->toBe(0)
        ->and(json_decode((string) $tenantDb->run($this->tenant, fn ($db) => $db->table('ai_payloads')->value('request')), true))->toBe(['a' => 1]);
});
