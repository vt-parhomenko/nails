<?php

use App\Modules\Booking\Contracts\IdentityBookings;
use App\Modules\Clients\Actions\ResolveChannelIdentity;
use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Clients\Data\InboundIdentity;
use App\Modules\Clients\Data\PhoneClaim;
use App\Modules\Clients\Data\ResolvedIdentity;
use App\Modules\Clients\Enums\IdentityChannel;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\Api\MasterApi;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * Правила склейки за телефоном (арх. 4.5; задача 2.1.1): підтверджений номер (свій контакт Telegram) прив'язує
 * ідентичність автоматично й склеює клієнта без номера (client_merges, verified_phone), непідтверджений дає лише
 * candidate, і кандидат бачить лише записи, створені ним самим; майстер прив'язує й роз'єднує вручну.
 */

beforeEach(function () {
    Channels::useFakeDriver();
    $this->owner = MasterApi::member('owner', ['slug' => 'resolve-'.Str::lower(Str::random(6))]);
    $this->tenant = $this->owner['tenant'];
    $this->token = MasterApi::token($this->owner['user'], $this->tenant);
    $this->account = Channels::account($this->tenant);
});

function resolverIdentity(string $tenantId, string $userId = '7770001'): stdClass
{
    return Seed::db()->table('channel_identities')->where('tenant_id', $tenantId)->where('external_user_id', $userId)->sole();
}

function resolveTyped(string $tenantId, string $accountId, string $phone, string $userId = '7770001'): ResolvedIdentity
{
    return app(TenantDb::class)->run($tenantId, fn (Connection $db) => app(ResolveChannelIdentity::class)->handle($db, $tenantId, new InboundIdentity(
        channel: IdentityChannel::Telegram, channelAccountId: $accountId, externalUserId: $userId, profile: ['first_name' => 'Хтось'],
        at: CarbonImmutable::now(), inbound: true, phone: new PhoneClaim($phone, IdentityPhoneSource::Typed, verified: false),
    )));
}

/**
 * @param  array<string, mixed>  $attributes
 * @return array{id: string, public_id: string}
 */
function identityAppointment(string $tenantId, string $staffId, string $clientId, string $day, array $attributes = []): array
{
    $row = Seed::appointment($tenantId, $staffId, $clientId, "{$day} 08:00+00", "{$day} 09:00+00", $attributes);
    Seed::db()->table('appointments')->insert($row);

    return ['id' => $row['id'], 'public_id' => (string) Seed::db()->table('appointments')->where('id', $row['id'])->value('public_id')];
}

/** @return list<string> */
function visibleBookings(string $tenantId, string $identityId): array
{
    return app(TenantDb::class)->run($tenantId, fn () => app(IdentityBookings::class)->visibleTo(app(ChannelIdentities::class)->find($identityId)));
}

it('links the identity to the client with its own shared contact and marks it verified', function () {
    $client = Seed::client($this->tenant, '+380671230001');

    Channels::deliver($this, $this->account, Channels::update('text'))->assertOk();
    Channels::deliver($this, $this->account, Channels::update('contact_own'))->assertOk();

    $identity = resolverIdentity($this->tenant);
    $message = Seed::db()->table('messages')->where('tenant_id', $this->tenant)->whereNull('body')->sole();

    expect($identity->client_id)->toBe($client)
        ->and($identity->link_status)->toBe('verified')
        ->and($identity->phone_e164)->toBe('+380671230001')
        ->and($identity->phone_source)->toBe('telegram_contact')
        ->and($identity->phone_verified_at)->not->toBeNull()
        // Розмова переходить до клієнта тригером ідентичності.
        ->and(Seed::db()->table('conversations')->where('channel_identity_id', $identity->id)->value('client_id'))->toBe($client)
        ->and(json_decode($message->payload, true))->toEqual(['contact' => ['phone' => '+380671230001', 'own' => true]]);
});

it('merges the client of the identity without a phone into the client with the verified phone', function () {
    $owner = Seed::client($this->tenant, '+380671230001');
    $anonymous = Seed::client($this->tenant);
    Channels::deliver($this, $this->account, Channels::update('text'))->assertOk();
    $identityId = resolverIdentity($this->tenant)->id;
    $this->withToken($this->token)->postJson("/api/v1/channel-identities/{$identityId}/link", ['client_id' => $anonymous])->assertOk();

    Channels::deliver($this, $this->account, Channels::update('contact_own'))->assertOk();

    $merge = Seed::db()->table('client_merges')->where('tenant_id', $this->tenant)->sole();
    $identity = resolverIdentity($this->tenant);

    expect($merge->from_client_id)->toBe($anonymous)
        ->and($merge->into_client_id)->toBe($owner)
        ->and($merge->reason)->toBe('verified_phone')
        ->and($merge->performed_by_type)->toBe('system')
        ->and(json_decode($merge->snapshot, true)['identity_ids'] ?? null)->toBe([$identityId])
        ->and(Seed::db()->table('clients')->where('id', $anonymous)->value('merged_into_id'))->toBe($owner)
        ->and($identity->client_id)->toBe($owner)
        ->and($identity->link_status)->toBe('verified')
        ->and(Seed::db()->table('conversations')->where('channel_identity_id', $identityId)->value('client_id'))->toBe($owner);

    // Майстер може роз'єднати автоматичну склейку так само, як ручну.
    $this->withToken($this->token)->postJson("/api/v1/client-merges/{$merge->id}/revert")->assertOk();
    expect(resolverIdentity($this->tenant)->client_id)->toBe($anonymous);
});

it('fills the empty phone of the identity client with the verified number when nobody has it', function () {
    $client = Seed::client($this->tenant);
    Channels::deliver($this, $this->account, Channels::update('start'))->assertOk();
    $identityId = resolverIdentity($this->tenant)->id;
    $this->withToken($this->token)->postJson("/api/v1/channel-identities/{$identityId}/link", ['client_id' => $client])->assertOk();

    Channels::deliver($this, $this->account, Channels::update('contact_own'))->assertOk();

    $row = Seed::db()->table('clients')->where('id', $client)->first();
    $log = Seed::db()->table('action_log')->where('entity_id', $client)->where('operation', 'client.update')->sole();

    expect($row->phone_e164)->toBe('+380671230001')
        ->and($row->phone_source)->toBe('telegram_contact')
        ->and($row->phone_verified_at)->not->toBeNull()
        ->and(resolverIdentity($this->tenant)->link_status)->toBe('verified')
        ->and($log->actor_type)->toBe('system')
        ->and($log->after)->not->toContain('671230001');
});

it('keeps the verified phone on an unlinked identity until a client with it appears', function () {
    Channels::deliver($this, $this->account, Channels::update('contact_own'))->assertOk();

    $identity = resolverIdentity($this->tenant);

    expect($identity->client_id)->toBeNull()
        ->and($identity->link_status)->toBe('unlinked')
        ->and($identity->phone_e164)->toBe('+380671230001')
        ->and($identity->phone_verified_at)->not->toBeNull()
        ->and(Seed::db()->table('clients')->where('tenant_id', $this->tenant)->count())->toBe(0);
});

it('changes nothing for a contact of somebody else', function () {
    Seed::client($this->tenant, '+380671230002');

    Channels::deliver($this, $this->account, Channels::update('contact_foreign'))->assertOk();

    $identity = resolverIdentity($this->tenant);

    expect($identity->client_id)->toBeNull()
        ->and($identity->phone_e164)->toBeNull()
        ->and(Seed::db()->table('client_merges')->count())->toBe(0)
        ->and(Seed::db()->table('messages')->where('tenant_id', $this->tenant)->count())->toBe(1);
});

it('makes a typed number only a candidate that sees nothing but its own bookings', function () {
    $staff = $this->owner['staff'];
    $olena = Seed::client($this->tenant, '+380671230001');
    $olenaVisit = identityAppointment($this->tenant, $staff, $olena, '2026-12-20');

    // Хтось назвав номер Олени в чаті: лише кандидат.
    $resolved = resolveTyped($this->tenant, $this->account, '+380671230001');
    $ownBooking = identityAppointment($this->tenant, $staff, $olena, '2026-12-21', ['channel_identity_id' => $resolved->identityId]);

    expect($resolved->linkStatus->value)->toBe('candidate')
        ->and($resolved->clientId)->toBe($olena)
        // Кандидат не бачить чужого запису Олени — лише створений ним самим.
        ->and(visibleBookings($this->tenant, $resolved->identityId))->toBe([$ownBooking['id']])
        ->and(app(TenantDb::class)->run($this->tenant, fn () => app(IdentityBookings::class)->visibleByPublicId(
            app(ChannelIdentities::class)->find($resolved->identityId), $olenaVisit['public_id'])))->toBeNull();

    // Майстер підтверджує «Можливо, це Олена» → «Об'єднати»: тепер видно всі записи Олени.
    $this->withToken($this->token)->postJson("/api/v1/channel-identities/{$resolved->identityId}/link", ['client_id' => $olena])
        ->assertOk()->assertJsonPath('data.link_status', 'by_staff');
    expect(visibleBookings($this->tenant, $resolved->identityId))->toBe([$olenaVisit['id'], $ownBooking['id']]);

    // Роз'єднання повертає видимість лише своїх записів.
    $this->withToken($this->token)->postJson("/api/v1/channel-identities/{$resolved->identityId}/unlink")
        ->assertOk()->assertJsonPath('data.link_status', 'unlinked')->assertJsonPath('data.client_id', null);
    expect(visibleBookings($this->tenant, $resolved->identityId))->toBe([$ownBooking['id']]);
});

it('does not let a typed number move a trusted or verified identity', function () {
    $olena = Seed::client($this->tenant, '+380671230001');
    Seed::client($this->tenant, '+380671230003');

    Channels::deliver($this, $this->account, Channels::update('contact_own'))->assertOk();
    $resolved = resolveTyped($this->tenant, $this->account, '+380671230003');
    $identity = resolverIdentity($this->tenant);

    expect($resolved->clientId)->toBe($olena)
        ->and($identity->link_status)->toBe('verified')
        ->and($identity->phone_e164)->toBe('+380671230001');
});

it('drops a candidate guess that a new typed number no longer supports', function () {
    Seed::client($this->tenant, '+380671230001');

    expect(resolveTyped($this->tenant, $this->account, '+380671230001')->linkStatus->value)->toBe('candidate')
        ->and(resolveTyped($this->tenant, $this->account, '+380671239999')->linkStatus->value)->toBe('unlinked')
        ->and(resolverIdentity($this->tenant)->phone_e164)->toBe('+380671239999');
});
