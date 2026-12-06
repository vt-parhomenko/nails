<?php

use App\Modules\Clients\Actions\RememberClientAlias;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * client:erase (задача 1.2.6; арх. 5.3, 9.6, 15.2): після стирання ПД клієнта (і склеєного з ним) немає в жодній
 * таблиці схеми — зокрема в append-only журналах (scrub_client_pii), знімках склейок, ідентичностях, згодах і
 * збережених відповідях Idempotency-Key; агреговані записи лишаються.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['slug' => 'erase-test']);
    $this->tenant = $this->owner['tenant'];
    $this->token = MasterApi::token($this->owner['user'], $this->tenant);
    $this->service = Seed::service($this->tenant);
    Seed::bookingRules($this->tenant);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function eraseApi(object $test, string $method, string $uri, array $body = [], array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($test->token)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * Таблиці схеми public, рядок яких (як текст) містить будь-який із фрагментів.
 *
 * @param  list<string>  $needles
 * @return array<string, int>
 */
function tablesContaining(array $needles): array
{
    $db = Seed::db();
    $patterns = '{'.implode(',', array_map(fn (string $n) => '"%'.str_replace(['\\', '"'], ['\\\\', '\\"'], $n).'%"', $needles)).'}';
    $found = [];

    foreach ($db->select("select relname from pg_class where relnamespace = 'public'::regnamespace and relkind = 'r' order by relname") as $table) {
        $count = (int) $db->selectOne("select count(*) as c from \"{$table->relname}\" t where t::text ilike any (?::text[])", [$patterns])->c;

        if ($count > 0) {
            $found[$table->relname] = $count;
        }
    }

    return $found;
}

it('leaves no personal data of the client in any table', function () {
    $userAgentHash = hash('sha256', 'Mozilla/5.0 (Linux; Android 14; ПД-UA)');
    $client = eraseApi($this, 'POST', 'clients', ['display_name' => 'Ярослава Стиранко', 'phone' => '0671239876', 'notes' => 'Нотатка ПД-777'])
        ->assertCreated()->json('data.id');
    $merged = eraseApi($this, 'POST', 'clients', ['display_name' => 'Ярка Злитенко', 'phone' => '0501239876', 'notes' => 'Нотатка ПД-555'])
        ->assertCreated()->json('data.id');
    $bystander = eraseApi($this, 'POST', 'clients', ['display_name' => 'Сусідка Лишенко', 'phone' => '0931112233'])->assertCreated()->json('data.id');

    $appointment = eraseApi($this, 'POST', 'appointments', [
        'client_id' => $merged, 'service_id' => $this->service, 'start' => '2026-12-08T10:00:00+02:00', 'outside_hours' => true,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    eraseApi($this, 'PATCH', "appointments/{$appointment}", ['staff_note' => 'Нотатка майстра ПД-888'], ['If-Match' => '1'])->assertOk();
    Seed::db()->table('appointments')->where('id', $appointment)->update(['client_comment' => 'Коментар ПД-999', 'client_phone_snapshot' => '+380501239876']);
    eraseApi($this, 'POST', "clients/{$merged}/block", ['reason' => 'Причина ПД-444'])->assertOk();
    eraseApi($this, 'POST', 'clients/merge', ['from_client_id' => $merged, 'into_client_id' => $client])->assertCreated();

    $document = Seed::db()->table('consent_documents')->insertGetId([
        'id' => (string) Str::uuid7(), 'kind' => 'pd_consent', 'version' => 'v-erase', 'locale' => 'uk', 'body_md' => 'x', 'sha256' => str_repeat('a', 64),
    ]);
    Seed::db()->table('client_consents')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'client_id' => $client, 'consent_document_id' => $document,
        'rendered_sha256' => str_repeat('b', 64), 'purpose' => 'booking_and_reminders', 'source' => 'web',
        'ip_truncated' => '203.0.113.0', 'user_agent_hash' => $userAgentHash, 'evidence' => json_encode(['appointment_id' => $appointment]),
    ]);
    Seed::db()->table('channel_identities')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'channel' => 'telegram', 'external_user_id' => 'tg-7770001',
        'client_id' => $client, 'profile' => json_encode(['username' => 'yaroslava_pd', 'first_name' => 'Ярослава']), 'phone_e164' => '+380671239876',
    ]);
    app(TenantDb::class)->run($this->tenant, fn ($db) => app(RememberClientAlias::class)->handle($db, $this->tenant, $client, 'Ярчик'));
    // ПД, які могли б потрапити в append-only журнали: їх прибирає scrub_client_pii().
    Seed::db()->table('action_log')->insert([
        'tenant_id' => $this->tenant, 'actor_type' => 'staff', 'entity_type' => 'client', 'entity_id' => $client,
        'operation' => 'client.legacy', 'after' => json_encode(['display_name' => 'Ярослава Стиранко', 'phone' => '+380671239876', 'kept' => 1]),
    ]);
    Seed::db()->table('appointment_events')->insert([
        'tenant_id' => $this->tenant, 'appointment_id' => $appointment, 'event' => 'updated', 'actor_type' => 'staff',
        'data' => json_encode(['client_name' => 'Ярка Злитенко', 'kept' => 1]),
    ]);

    $needles = ['Ярослава', 'Стиранко', 'Ярка', 'Злитенко', '671239876', '501239876', 'ПД-777', 'ПД-555', 'ПД-888', 'ПД-999', 'ПД-444',
        'ярчик', 'yaroslava_pd', 'tg-7770001', '203.0.113', $userAgentHash];

    expect(array_keys(tablesContaining($needles)))->toEqualCanonicalizing([
        'action_log', 'appointment_events', 'appointments', 'channel_identities', 'client_aliases', 'client_consents', 'client_merges',
        'clients', 'idempotency_keys',
    ]);

    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => $client])
        ->expectsOutputToContain('клієнтів — 2, знеособлено записів — 1')
        ->assertSuccessful();

    expect(tablesContaining($needles))->toBe([]);

    $erased = Seed::db()->table('clients')->whereIn('id', [$client, $merged])->get();
    expect($erased->pluck('display_name')->unique()->all())->toBe([__('clients.erased_name')])
        ->and($erased->whereNull('erased_at')->count())->toBe(0)
        ->and(Seed::db()->table('clients')->where('id', $bystander)->value('display_name'))->toBe('Сусідка Лишенко')
        ->and(Seed::db()->table('appointments')->where('id', $appointment)->first())->toMatchObject([
            'status' => 'confirmed', 'total_price_amount' => 50000, 'client_name_snapshot' => __('clients.erased_name'), 'client_id' => $client,
        ])
        ->and(json_decode((string) Seed::db()->table('action_log')->where('operation', 'client.legacy')->value('after'), true))->toBe(['kept' => 1])
        ->and(Seed::db()->table('client_consents')->where('client_id', $client)->count())->toBe(1)
        ->and(Seed::db()->table('action_log')->where('operation', 'client.erase')->value('actor_type'))->toBe('ops');

    eraseApi($this, 'GET', "clients/{$client}")->assertNotFound();
    eraseApi($this, 'GET', 'clients')->assertOk()->assertJsonPath('data.*.id', [$bystander]);

    // Повторний запуск безпечний.
    $this->artisan('client:erase', ['tenant' => $this->tenant, 'client' => $client])->assertSuccessful();
});

it('refuses to erase a merged client directly and an unknown one', function () {
    $into = eraseApi($this, 'POST', 'clients', ['display_name' => 'Олена'])->assertCreated()->json('data.id');
    $from = eraseApi($this, 'POST', 'clients', ['display_name' => 'Лена'])->assertCreated()->json('data.id');
    eraseApi($this, 'POST', 'clients/merge', ['from_client_id' => $from, 'into_client_id' => $into])->assertCreated();

    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => $from])->expectsOutputToContain($into)->assertFailed();
    $this->artisan('client:erase', ['tenant' => 'erase-test', 'client' => (string) Str::uuid7()])->assertFailed();
    $this->artisan('client:erase', ['tenant' => 'no-such-tenant', 'client' => $into])->assertFailed();
    $this->artisan('client:erase', ['tenant' => Seed::tenant(), 'client' => $into])->assertFailed();

    expect(Seed::db()->table('clients')->whereNotNull('erased_at')->count())->toBe(0);
});
