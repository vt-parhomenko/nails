<?php

use App\Modules\Clients\Actions\ResolveChannelIdentity;
use App\Modules\Clients\Data\InboundIdentity;
use App\Modules\Clients\Data\PhoneClaim;
use App\Modules\Clients\Enums\IdentityChannel;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * POST /api/v1/channel-identities/{id}/link|unlink і канали в картці клієнта (арх. 4.5, 7.4; задача 2.1.1): лише власник,
 * ідентичність іншого тенанта — 404, невідомий чи склеєний клієнт — 422, журнал без ПД.
 */

beforeEach(function () {
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'links-'.Str::lower(Str::random(6))]);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->account = Channels::account($this->tenant);
    $this->client = Seed::client($this->tenant, '+380671230001');
    // Кандидат: хтось увів номер клієнтки в чаті (номер не підтверджено).
    $this->identity = candidateIdentity($this->tenant, $this->account, '+380671230001');
});

function candidateIdentity(string $tenantId, string $accountId, string $phone, string $userId = '7770001'): string
{
    return app(TenantDb::class)->run($tenantId, fn (Connection $db) => app(ResolveChannelIdentity::class)->handle($db, $tenantId, new InboundIdentity(
        channel: IdentityChannel::Telegram, channelAccountId: $accountId, externalUserId: $userId,
        profile: ['first_name' => 'Олена', 'last_name' => 'Чатова', 'username' => '@olena_chat'], at: CarbonImmutable::now(), inbound: true, started: true,
        phone: new PhoneClaim($phone, IdentityPhoneSource::Typed, verified: false),
    )))->identityId;
}

function linksApi(object $test, string $token, string $method, string $uri, array $body = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token)->json($method, '/api/v1/'.$uri, $body);
}

it('shows the channels of a client in the card, candidates last', function () {
    $verified = Seed::db()->table('channel_identities')->insertGetId([
        'id' => (string) Str::uuid7(), 'tenant_id' => $this->tenant, 'channel' => 'sms', 'external_user_id' => '+380671230001',
        'client_id' => $this->client, 'link_status' => 'verified', 'phone_e164' => '+380671230001', 'phone_source' => 'staff',
        'phone_verified_at' => now(), 'created_at' => now()->addMinute(),
    ]);

    linksApi($this, $this->ownerToken, 'GET', "clients/{$this->client}")
        ->assertOk()
        ->assertJsonCount(2, 'data.channels')
        ->assertJsonPath('data.channels.0.id', $verified)
        ->assertJsonPath('data.channels.0.phone_verified', true)
        ->assertJsonPath('data.channels.1.id', $this->identity)
        ->assertJsonPath('data.channels.1.channel', 'telegram')
        ->assertJsonPath('data.channels.1.link_status', 'candidate')
        ->assertJsonPath('data.channels.1.display_name', 'Олена Чатова')
        ->assertJsonPath('data.channels.1.username', 'olena_chat')
        ->assertJsonPath('data.channels.1.phone', '+380671230001')
        ->assertJsonPath('data.channels.1.phone_verified', false)
        ->assertJsonPath('data.channels.1.can_message', true)
        ->assertJsonPath('data.channels.1.bot_blocked', false);

    // У списку клієнтів каналів немає (лише картка).
    expect(linksApi($this, $this->ownerToken, 'GET', 'clients')->assertOk()->json('data.0'))->not->toHaveKey('channels');
});

it('lets the owner link a candidate to the client and unlink it again', function () {
    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/link", ['client_id' => $this->client])
        ->assertOk()
        ->assertJsonPath('data.id', $this->identity)
        ->assertJsonPath('data.client_id', $this->client)
        ->assertJsonPath('data.link_status', 'by_staff');

    // Повтор — без змін і без нового рядка журналу.
    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/link", ['client_id' => $this->client])->assertOk();

    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/unlink")
        ->assertOk()
        ->assertJsonPath('data.client_id', null)
        ->assertJsonPath('data.link_status', 'unlinked');
    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/unlink")->assertOk();

    $log = Seed::db()->table('action_log')->where('tenant_id', $this->tenant)->where('entity_type', 'channel_identity')->orderBy('id')->get();

    expect($log->pluck('operation')->all())->toBe(['channel_identity.link', 'channel_identity.unlink'])
        ->and($log->pluck('actor_type')->unique()->all())->toBe(['staff'])
        ->and($log->pluck('user_id')->unique()->all())->toBe([$this->owner['user']])
        ->and($log->implode('after', ' '))->not->toContain('671230001')->not->toContain('Олена')
        ->and(json_decode((string) $log[0]->before, true))->toEqual(['client_id' => $this->client, 'link_status' => 'candidate']);

    // Журнал дій застосунку називає дію людськими словами.
    expect(linksApi($this, $this->ownerToken, 'GET', 'action-log')->assertOk()->json('data.*.title'))
        ->toContain('Месенджер клієнтки прив\'язано до її картки', 'Месенджер відокремлено від картки клієнтки');
});

it('moves the identity and its conversation to another client', function () {
    Channels::useFakeDriver();
    Channels::deliver($this, $this->account, Channels::update('text'))->assertOk();
    $other = Seed::client($this->tenant);

    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/link", ['client_id' => $other])
        ->assertOk()->assertJsonPath('data.client_id', $other);

    expect(Seed::db()->table('conversations')->where('channel_identity_id', $this->identity)->value('client_id'))->toBe($other);
});

it('lets only the owner link or unlink', function (string $action) {
    linksApi($this, $this->masterToken, 'POST', "channel-identities/{$this->identity}/{$action}", ['client_id' => $this->client])
        ->assertForbidden()->assertJsonPath('code', 'forbidden');

    expect(Seed::db()->table('channel_identities')->where('id', $this->identity)->value('link_status'))->toBe('candidate');
})->with(['link', 'unlink']);

it('answers 404 for an identity of another tenant and 422 for an unknown or merged client', function () {
    $other = MasterApi::member('owner');
    $foreign = candidateIdentity($other['tenant'], Channels::account($other['tenant']), '+380671230009');
    $foreignClient = Seed::client($other['tenant']);
    $merged = Seed::client($this->tenant);
    Seed::db()->table('clients')->where('id', $merged)->update(['merged_into_id' => $this->client]);

    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$foreign}/link", ['client_id' => $this->client])->assertNotFound();
    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$foreign}/unlink")->assertNotFound();
    linksApi($this, $this->ownerToken, 'POST', 'channel-identities/'.Str::uuid7().'/unlink')->assertNotFound();

    foreach ([$foreignClient, $merged, (string) Str::uuid7()] as $client) {
        linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/link", ['client_id' => $client])
            ->assertUnprocessable()->assertJsonPath('code', 'validation_failed')->assertJsonValidationErrors(['client_id'])
            ->assertDontSee($foreignClient);
    }

    linksApi($this, $this->ownerToken, 'POST', "channel-identities/{$this->identity}/link", ['client_id' => 'not-a-uuid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['client_id']);

    expect(Seed::db()->table('channel_identities')->where('id', $foreign)->value('client_id'))->not->toBe($this->client)
        ->and(Seed::db()->table('channel_identities')->where('id', $this->identity)->value('link_status'))->toBe('candidate');
});
