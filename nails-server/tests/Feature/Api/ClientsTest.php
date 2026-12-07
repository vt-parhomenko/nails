<?php

use App\Modules\Clients\Actions\RememberClientAlias;
use App\Modules\Clients\Actions\SeedNameVariants;
use App\Modules\Clients\Events\ClientsChanged;
use App\Modules\Ops\Console\Commands\NamesSeedCommand;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * Клієнти в API майстра (задача 1.2.6; арх. 4.5, 5.6, 7.4, 8.5.5): картка, пошук («Лена» знаходить Олену й Альону),
 * чорний список (запис від заблокованого клієнта не створюється, аудит переживає відкат), склейка й роз'єднання
 * (роз'єднання повертає стан до склейки), лічильники візитів, видимість у студії, ізоляція тенантів.
 *
 * Студія: власниця Олена й майстриня Марія. «Зараз» — понеділок 07.12.2026 08:00 за Києвом.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'olena-nails']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->service = Seed::service($this->tenant, 60, ['name' => 'Манікюр', 'price_amount' => 50000]);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function clientsApi(object $test, string $method, string $uri, array $body = [], ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->ownerToken)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * @param  array<string, mixed>  $body
 */
function newClientId(object $test, string $name, ?string $phone = null, array $body = [], ?string $token = null): string
{
    return clientsApi($test, 'POST', 'clients', ['display_name' => $name, 'phone' => $phone, ...$body], $token)->assertCreated()->json('data.id');
}

/**
 * Запис клієнта напряму (Seed): лічильники він не змінює, бо пише в обхід Actions.
 *
 * @param  array<string, mixed>  $attributes
 */
function clientAppointment(object $test, string $clientId, string $localStart, ?string $staffId = null, array $attributes = []): string
{
    $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv');
    $row = Seed::appointment($test->tenant, $staffId ?? $test->owner['staff'], $clientId, $start->toIso8601String(), $start->addHour()->toIso8601String(),
        array_merge(['total_duration_min' => 60, 'total_price_amount' => 50000], $attributes));
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($test->tenant, $row['id'], $test->service);

    return $row['id'];
}

function seedNameVariants(): void
{
    /** @var array<string, list<string>> $data */
    $data = require base_path(NamesSeedCommand::DATA_FILE);
    app(SeedNameVariants::class)->handle(Seed::db(), $data);
}

/**
 * @return list<string>
 */
function clientSearch(object $test, string $query, ?string $token = null): array
{
    return clientsApi($test, 'GET', 'clients?q='.urlencode($query), token: $token)->assertOk()->json('data.*.display_name');
}

function clientRow(string $clientId): object
{
    return Seed::db()->table('clients')->where('id', $clientId)->sole();
}

describe('card', function () {
    it('creates a client with a normalized phone and logs no personal data', function () {
        Event::fake([ClientsChanged::class]);

        $response = clientsApi($this, 'POST', 'clients', ['display_name' => '  Олена   Петрівна ', 'phone' => '067 111 22 33', 'notes' => 'Алергія на ацетон'])
            ->assertCreated();

        $id = $response->json('data.id');
        expect($response->json('data.created_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+0[23]:00$/');
        $response->assertJson(['data' => [
            'id' => $id,
            'display_name' => 'Олена Петрівна',
            'phone' => '+380671112233',
            'notes' => 'Алергія на ацетон',
            'first_channel' => 'staff_app',
            'created_by_staff_id' => $this->owner['staff'],
            'preferred_staff_id' => null,
            'is_blocked' => false,
            'blocked_at' => null,
            'blocked_reason' => null,
            'blocked_by' => null,
            'visits_count' => 0,
            'completed_visits_count' => 0,
            'no_show_count' => 0,
            'last_visit_at' => null,
            'version' => 1,
        ]])->assertJsonCount(17, 'data');

        expect(clientRow($id))->toMatchObject(['phone_source' => 'staff', 'search_name' => 'олена петрівна']);

        $log = Seed::db()->table('action_log')->where('tenant_id', $this->tenant)->sole();
        expect($log)->toMatchObject(['operation' => 'client.create', 'entity_id' => $id, 'actor_type' => 'staff', 'actor_id' => $this->owner['staff']])
            ->and(json_decode((string) $log->after, true))->toEqual(['has_phone' => true, 'has_notes' => true, 'first_channel' => 'staff_app'])
            ->and((string) $log->after)->not->toContain('Олена')->not->toContain('0671112233');
        Event::assertDispatched(ClientsChanged::class, fn (ClientsChanged $e) => $e->clientIds === [$id]);
    });

    it('refuses a phone that another live client already has, and validates the fields', function () {
        newClientId($this, 'Олена', '+380671112233');

        clientsApi($this, 'POST', 'clients', ['display_name' => 'Ще Олена', 'phone' => '0671112233'])
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonPath('errors.phone.0', __('clients.phone_taken'));

        clientsApi($this, 'POST', 'clients', ['display_name' => '   ', 'phone' => '044 123 45 67', 'notes' => str_repeat('a', 2001)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display_name', 'phone', 'notes'], 'errors');

        expect(Seed::db()->table('clients')->count())->toBe(1);
    });

    it('lists live clients by name in cursor pages, the blacklist separately', function () {
        $ira = newClientId($this, 'Ірина');
        $anna = newClientId($this, 'Анна');
        $zoya = newClientId($this, 'Зоя');
        Seed::client(Seed::tenant()); // чужий тенант
        Seed::db()->table('clients')->where('id', $zoya)->update(['blocked_at' => now()]);

        clientsApi($this, 'GET', 'clients?per_page=2')->assertOk()
            ->assertJsonPath('data.*.id', [$anna, $zoya])
            ->assertJsonPath('meta.per_page', 2);
        $next = clientsApi($this, 'GET', 'clients?per_page=2')->json('meta.next_cursor');
        clientsApi($this, 'GET', 'clients?per_page=2&cursor='.$next)->assertOk()
            ->assertJsonPath('data.*.id', [$ira])
            ->assertJsonPath('meta.next_cursor', null);

        clientsApi($this, 'GET', 'clients?blocked=1')->assertOk()->assertJsonPath('data.*.id', [$zoya]);
    });

    it('changes the card with If-Match and keeps the version when nothing changes', function () {
        $id = newClientId($this, 'Олена', '+380671112233');
        $other = newClientId($this, 'Марина', '+380501234567');

        clientsApi($this, 'PATCH', "clients/{$id}", ['notes' => 'x'])->assertStatus(428)->assertJsonPath('code', 'precondition_required');
        clientsApi($this, 'PATCH', "clients/{$id}", ['notes' => 'x'], headers: ['If-Match' => '7'])->assertStatus(412);

        clientsApi($this, 'PATCH', "clients/{$id}", ['display_name' => 'Олена Ковальчук', 'phone' => null, 'notes' => ' Любить нюд '], headers: ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.display_name', 'Олена Ковальчук')
            ->assertJsonPath('data.phone', null)
            ->assertJsonPath('data.notes', 'Любить нюд')
            ->assertJsonPath('data.version', 2);

        clientsApi($this, 'PATCH', "clients/{$id}", ['display_name' => 'Олена Ковальчук'], headers: ['If-Match' => '2'])->assertOk()->assertJsonPath('data.version', 2);

        clientsApi($this, 'PATCH', "clients/{$id}", ['phone' => '+380501234567'], headers: ['If-Match' => '2'])
            ->assertUnprocessable()->assertJsonPath('errors.phone.0', __('clients.phone_taken'));

        expect(Seed::db()->table('action_log')->where('entity_id', $id)->orderBy('id')->pluck('after')->map(fn ($a) => json_decode((string) $a, true))->last())
            ->toBe(['changed' => ['display_name', 'phone_e164', 'notes']])
            ->and(clientRow($other)->phone_e164)->toBe('+380501234567');
    });

    it('does not show clients of another tenant', function () {
        $foreign = Seed::client(Seed::tenant(), '+380671112233');

        clientsApi($this, 'GET', "clients/{$foreign}")->assertNotFound();
        clientsApi($this, 'PATCH', "clients/{$foreign}", ['notes' => 'x'], headers: ['If-Match' => '1'])->assertNotFound();
        clientsApi($this, 'POST', "clients/{$foreign}/block")->assertNotFound();
        clientsApi($this, 'GET', "clients/{$foreign}/history")->assertNotFound();
        clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $foreign, 'into_client_id' => newClientId($this, 'Олена')])->assertNotFound();
        clientsApi($this, 'GET', 'clients/not-a-uuid')->assertNotFound();

        expect(clientRow($foreign)->notes)->toBeNull();
    });
});

describe('search', function () {
    beforeEach(function () {
        seedNameVariants();
        $this->olena = newClientId($this, 'Олена Петрівна', '+380671112233');
        $this->alyona = newClientId($this, 'Альона');
        $this->lena = newClientId($this, 'Лєна Коваль');
        $this->irina = newClientId($this, 'Ірина', '+380509998877');
        $this->alla = newClientId($this, 'Алла');
    });

    it('finds Olena and Alyona by «Лена», the exact name first', function () {
        expect(clientSearch($this, 'Лена'))->toBe(['Лєна Коваль', 'Олена Петрівна', 'Альона'])
            ->and(clientSearch($this, 'Лєна'))->toBe(['Лєна Коваль', 'Олена Петрівна', 'Альона'])
            ->and(clientSearch($this, 'альона'))->toContain('Олена Петрівна', 'Альона', 'Лєна Коваль')
            ->and(clientSearch($this, 'Ира'))->toBe(['Ірина']);
    });

    it('matches every word, digits of the phone and the remembered alias', function () {
        expect(clientSearch($this, 'Лена Коваль'))->toBe(['Лєна Коваль'])
            ->and(clientSearch($this, '2233'))->toBe(['Олена Петрівна'])
            ->and(clientSearch($this, '067 111'))->toBe(['Олена Петрівна'])
            ->and(clientSearch($this, 'Олена 8877'))->toBe([])
            ->and(clientSearch($this, '12'))->toBe([])
            ->and(clientSearch($this, 'Петрівна'))->toBe(['Олена Петрівна']);

        app(TenantDb::class)->run($this->tenant, fn ($db) => app(RememberClientAlias::class)->handle($db, $this->tenant, $this->alyona, 'Лена'));

        expect(clientSearch($this, 'Лена')[0])->toBe('Альона');
    });

    it('tolerates a typo but not an unrelated name', function () {
        expect(clientSearch($this, 'Петрівнна'))->toBe(['Олена Петрівна'])
            ->and(clientSearch($this, 'Тамара'))->toBe([]);
    });

    it('returns a single page of the best matches', function () {
        clientsApi($this, 'GET', 'clients?q=Лена&per_page=2')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.next_cursor', null);
    });
});

describe('studio visibility', function () {
    beforeEach(function () {
        $this->own = newClientId($this, 'Клієнтка Марії', token: $this->masterToken);
        $this->booked = newClientId($this, 'Записана до Марії');
        $this->foreign = newClientId($this, 'Клієнтка Олени');
        $this->bookedAppointment = clientAppointment($this, $this->booked, '2026-12-01 10:00', $this->master['staff'], ['status' => 'cancelled']);
        $this->foreignAppointment = clientAppointment($this, $this->booked, '2026-12-02 10:00', $this->owner['staff']);
        clientAppointment($this, $this->foreign, '2026-12-03 10:00', $this->owner['staff']);
    });

    it('shows a master only the clients they created or have appointments with', function () {
        clientsApi($this, 'GET', 'clients', token: $this->masterToken)->assertOk()
            ->assertJsonPath('data.*.id', [$this->booked, $this->own]);
        clientsApi($this, 'GET', "clients/{$this->foreign}", token: $this->masterToken)->assertNotFound();
        clientsApi($this, 'PATCH', "clients/{$this->foreign}", ['notes' => 'x'], $this->masterToken, ['If-Match' => '1'])->assertNotFound();
        clientsApi($this, 'GET', "clients/{$this->foreign}/history", token: $this->masterToken)->assertNotFound();
        clientsApi($this, 'GET', 'clients?q=Клієнтка', token: $this->masterToken)->assertOk()->assertJsonPath('data.*.id', [$this->own]);

        clientsApi($this, 'GET', 'clients')->assertOk()->assertJsonCount(3, 'data');
    });

    it('shows a master only their own appointments in the history of a client', function () {
        clientsApi($this, 'GET', "clients/{$this->booked}/history", token: $this->masterToken)->assertOk()
            ->assertJsonPath('data.*.id', [$this->bookedAppointment]);

        clientsApi($this, 'GET', "clients/{$this->booked}/history")->assertOk()
            ->assertJsonPath('data.*.id', [$this->foreignAppointment, $this->bookedAppointment])
            ->assertJsonPath('data.0.client.id', $this->booked);
    });

    it('lets only the owner block and merge clients', function () {
        clientsApi($this, 'POST', "clients/{$this->own}/block", token: $this->masterToken)->assertForbidden();
        clientsApi($this, 'POST', "clients/{$this->own}/unblock", token: $this->masterToken)->assertForbidden();
        clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $this->own, 'into_client_id' => $this->booked], $this->masterToken)->assertForbidden();

        expect(clientRow($this->own)->blocked_at)->toBeNull();
    });
});

describe('blacklist', function () {
    it('blocks and unblocks a client with the reason and the author', function () {
        $id = newClientId($this, 'Олена', '+380671112233');

        clientsApi($this, 'POST', "clients/{$id}/block", ['reason' => 'Двічі не прийшла'])->assertOk()
            ->assertJsonPath('data.is_blocked', true)
            ->assertJsonPath('data.blocked_reason', 'Двічі не прийшла')
            ->assertJsonPath('data.blocked_by', $this->owner['staff'])
            ->assertJsonPath('data.version', 2);
        expect(clientRow($id)->blocked_at)->not->toBeNull();
        clientsApi($this, 'POST', "clients/{$id}/block", ['reason' => 'Двічі не прийшла'])->assertOk()->assertJsonPath('data.version', 2);

        clientsApi($this, 'POST', "clients/{$id}/unblock")->assertOk()
            ->assertJsonPath('data.is_blocked', false)
            ->assertJsonPath('data.blocked_reason', null)
            ->assertJsonPath('data.blocked_by', null)
            ->assertJsonPath('data.version', 3);

        $logs = Seed::db()->table('action_log')->where('entity_id', $id)->orderBy('id')->get();
        expect($logs->pluck('operation')->all())->toBe(['client.create', 'client.block', 'client.unblock'])
            ->and(json_decode((string) $logs[1]->after, true))->toEqual(['blocked' => true, 'has_reason' => true])
            ->and((string) $logs[1]->after)->not->toContain('прийшла');
    });

    it('rejects a web booking of a blocked client while the audit survives the rollback', function () {
        PublicApi::fakeTurnstile();
        $fixture = PublicApi::tenant();
        $owner = MasterApi::member('owner', tenantId: $fixture['tenant']);
        $token = MasterApi::token($owner['user'], $fixture['tenant']);
        $client = clientsApi($this, 'POST', 'clients', ['display_name' => 'Ірина', 'phone' => '0671234567'], $token)->assertCreated()->json('data.id');
        clientsApi($this, 'POST', "clients/{$client}/block", ['reason' => 'Хамить'], $token)->assertOk();

        $book = function (string $phone) use ($fixture): TestResponse {
            $this->flushHeaders();
            app('auth')->forgetGuards();

            return $this->withHeader('Idempotency-Key', PublicApi::key())
                ->postJson("/api/public/v1/{$fixture['slug']}/bookings", PublicApi::booking($fixture, overrides: ['phone' => $phone]));
        };

        $book('+38 067 123 45 67')->assertUnprocessable()->assertJsonPath('code', 'contact_master');

        expect(Seed::db()->table('appointments')->where('tenant_id', $fixture['tenant'])->count())->toBe(0)
            ->and(Seed::db()->table('action_log')->where('entity_id', $client)->where('operation', 'booking.rejected_blocked_client')->count())->toBe(1);

        clientsApi($this, 'POST', "clients/{$client}/unblock", token: $token)->assertOk();
        $book('0671234567')->assertCreated();

        expect(Seed::db()->table('appointments')->where('tenant_id', $fixture['tenant'])->value('client_id'))->toBe($client);
    });
});

describe('merge and revert', function () {
    it('merges a client into another and the revert restores the state before the merge', function () {
        $from = newClientId($this, 'Лена', '+380671112233', ['notes' => 'Записувалась через сайт']);
        $into = newClientId($this, 'Олена Петрівна', null, ['notes' => 'Постійна']);
        clientsApi($this, 'POST', "clients/{$from}/block", ['reason' => 'Не прийшла'])->assertOk();
        $fromAppointment = clientAppointment($this, $from, '2026-12-01 10:00', attributes: ['status' => 'completed']);
        $intoAppointment = clientAppointment($this, $into, '2026-12-02 10:00', attributes: ['status' => 'no_show']);
        $consent = Seed::db()->table('client_consents')->insertGetId([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'client_id' => $from,
            'consent_document_id' => Seed::db()->table('consent_documents')->insertGetId([
                'id' => (string) Str::uuid7(), 'kind' => 'pd_consent', 'version' => 'v1', 'locale' => 'uk', 'body_md' => 'x', 'sha256' => str_repeat('a', 64),
            ]),
            'rendered_sha256' => str_repeat('b', 64), 'purpose' => 'booking_and_reminders', 'source' => 'web',
        ]);
        $identity = Seed::db()->table('channel_identities')->insertGetId([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'channel' => 'telegram', 'channel_account_id' => Channels::account($this->tenant),
            'external_user_id' => '12345', 'client_id' => $from, 'link_status' => 'by_staff',
        ]);
        app(TenantDb::class)->run($this->tenant, function ($db) use ($from, $into) {
            app(RememberClientAlias::class)->handle($db, $this->tenant, $from, 'Леночка');
            app(RememberClientAlias::class)->handle($db, $this->tenant, $from, 'Олена П');
            app(RememberClientAlias::class)->handle($db, $this->tenant, $into, 'Олена П');
        });

        $snapshot = fn (string $id): array => collect((array) clientRow($id))->except(['version', 'updated_at', 'visits_count', 'completed_visits_count', 'no_show_count', 'last_visit_at'])->all();
        $relations = fn (): array => [
            Seed::db()->table('appointments')->orderBy('id')->pluck('client_id', 'id')->all(),
            Seed::db()->table('client_consents')->pluck('client_id', 'id')->all(),
            Seed::db()->table('channel_identities')->pluck('client_id', 'id')->all(),
            Seed::db()->table('client_aliases')->orderBy('id')->get(['client_id', 'alias_normalized'])->map(fn ($a) => (array) $a)->all(),
        ];
        $beforeFrom = $snapshot($from);
        $beforeInto = $snapshot($into);
        $beforeRelations = $relations();

        $merge = clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $from, 'into_client_id' => $into])->assertCreated()
            ->assertJsonPath('data.from_client_id', $from)
            ->assertJsonPath('data.reason', 'manual')
            ->assertJsonPath('data.reverted_at', null)
            ->assertJsonPath('data.into_client.display_name', 'Олена Петрівна')
            ->assertJsonPath('data.into_client.phone', '+380671112233')
            ->assertJsonPath('data.into_client.notes', "Постійна\n\nЗаписувалась через сайт")
            ->assertJsonPath('data.into_client.is_blocked', true)
            ->assertJsonPath('data.into_client.blocked_reason', 'Не прийшла')
            ->assertJsonPath('data.into_client.visits_count', 2)
            ->assertJsonPath('data.into_client.completed_visits_count', 1)
            ->assertJsonPath('data.into_client.no_show_count', 1)
            ->json('data.id');

        clientsApi($this, 'GET', "clients/{$from}")->assertNotFound();
        clientsApi($this, 'GET', 'clients')->assertOk()->assertJsonPath('data.*.id', [$into]);
        clientsApi($this, 'GET', "clients/{$into}/history")->assertOk()->assertJsonPath('data.*.id', [$intoAppointment, $fromAppointment]);
        expect(Seed::db()->table('client_consents')->where('id', $consent)->value('client_id'))->toBe($into)
            ->and(Seed::db()->table('channel_identities')->where('id', $identity)->value('client_id'))->toBe($into)
            ->and(Seed::db()->table('client_aliases')->where('client_id', $into)->pluck('alias_normalized')->sort()->values()->all())->toBe(['леночка', 'олена п']);

        // Номер from тепер в into: такий самий номер не створює нового клієнта.
        clientsApi($this, 'POST', 'clients', ['display_name' => 'X', 'phone' => '+380671112233'])->assertUnprocessable();

        clientsApi($this, 'POST', "client-merges/{$merge}/revert")->assertOk()
            ->assertJsonPath('data.from_client.visits_count', 1)
            ->assertJsonPath('data.into_client.visits_count', 1)
            ->assertJsonPath('data.into_client.phone', null);

        expect($snapshot($from))->toEqual($beforeFrom)
            ->and($snapshot($into))->toEqual($beforeInto)
            ->and($relations())->toEqual($beforeRelations);

        clientsApi($this, 'POST', "client-merges/{$merge}/revert")->assertUnprocessable()
            ->assertJsonPath('errors.merge.0', __('clients.merge_already_reverted'));

        expect(Seed::db()->table('action_log')->where('tenant_id', $this->tenant)->whereIn('operation', ['client.merge', 'client.merge_revert'])->orderBy('id')->pluck('operation')->all())
            ->toBe(['client.merge', 'client.merge_revert']);
    });

    it('keeps changes made after the merge and what was created for the merged client', function () {
        $from = newClientId($this, 'Лена', '+380671112233');
        $into = newClientId($this, 'Олена');
        $merge = clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $from, 'into_client_id' => $into])->assertCreated()->json('data.id');
        clientsApi($this, 'PATCH', "clients/{$into}", ['notes' => 'Нове'], headers: ['If-Match' => '2'])->assertOk();
        $later = clientAppointment($this, $into, '2026-12-04 10:00');

        clientsApi($this, 'POST', "client-merges/{$merge}/revert")->assertOk();

        expect(clientRow($into)->notes)->toBe('Нове')
            ->and(clientRow($into)->phone_e164)->toBeNull()
            ->and(clientRow($from)->phone_e164)->toBe('+380671112233')
            ->and(Seed::db()->table('appointments')->where('id', $later)->value('client_id'))->toBe($into);
    });

    it('refuses to merge a client with itself or a merged one and to revert after the client changed', function () {
        $a = newClientId($this, 'А');
        $b = newClientId($this, 'Б');
        $c = newClientId($this, 'В');

        clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $a, 'into_client_id' => $a])->assertUnprocessable()->assertJsonValidationErrors(['into_client_id'], 'errors');
        $first = clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $a, 'into_client_id' => $b])->assertCreated()->json('data.id');
        clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $a, 'into_client_id' => $c])->assertUnprocessable()
            ->assertJsonPath('errors.from_client_id.0', __('clients.merge_not_live'));
        clientsApi($this, 'POST', 'clients/merge', ['from_client_id' => $b, 'into_client_id' => $c])->assertCreated();

        clientsApi($this, 'POST', "client-merges/{$first}/revert")->assertUnprocessable()
            ->assertJsonPath('errors.merge.0', __('clients.merge_changed'));
        clientsApi($this, 'POST', 'client-merges/'.Str::uuid7().'/revert')->assertNotFound();
    });
});

describe('visit counters', function () {
    it('recounts the visits of the client on every appointment change', function () {
        $week = [];
        foreach ([1, 2, 3, 4, 5] as $day) {
            $week[] = [$day, '09:00', '18:00', 'work'];
        }
        Seed::bookingRules($this->tenant);
        Seed::weeklyTemplate($this->tenant, $this->owner['staff'], '2026-11-01', null, $week);
        $client = newClientId($this, 'Олена');
        $book = fn (string $start) => clientsApi($this, 'POST', 'appointments', ['client_id' => $client, 'service_id' => $this->service, 'start' => $start],
            headers: ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        $past = $book('2026-12-03T10:00:00+02:00');
        $future = $book('2026-12-08T10:00:00+02:00');
        $cancelled = $book('2026-12-09T10:00:00+02:00');
        expect(clientRow($client))->toMatchObject(['visits_count' => 3, 'completed_visits_count' => 0, 'no_show_count' => 0, 'last_visit_at' => null, 'version' => 1]);

        clientsApi($this, 'POST', "appointments/{$past}/complete")->assertOk();
        clientsApi($this, 'POST', "appointments/{$cancelled}/cancel")->assertOk();
        expect(clientRow($client))->toMatchObject(['visits_count' => 2, 'completed_visits_count' => 1, 'version' => 1])
            ->and(CarbonImmutable::parse(clientRow($client)->last_visit_at)->equalTo(CarbonImmutable::parse('2026-12-03 08:00:00', 'UTC')))->toBeTrue();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 12:00:00', 'UTC'));
        clientsApi($this, 'POST', "appointments/{$future}/no-show")->assertOk();
        clientsApi($this, 'GET', "clients/{$client}")->assertOk()
            ->assertJsonPath('data.visits_count', 2)
            ->assertJsonPath('data.completed_visits_count', 1)
            ->assertJsonPath('data.no_show_count', 1)
            ->assertJsonPath('data.last_visit_at', '2026-12-03T10:00:00+02:00');
    });
});
