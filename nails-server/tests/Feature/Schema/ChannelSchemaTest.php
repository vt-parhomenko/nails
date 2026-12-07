<?php

use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * Схема каналів (задача 2.1.1; арх. 4.5, 4.7, 5.3): обмеження channel_accounts і ідентичностей, тригер клієнта
 * розмови, дедуплікація inbound_events і messages, SECURITY DEFINER-функції вебхука й health-check.
 */

function channelIdentityRow(string $tenantId, ?string $accountId, array $attributes = []): array
{
    return array_merge([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'channel' => 'telegram', 'channel_account_id' => $accountId,
        'external_user_id' => (string) random_int(1_000_000, 9_999_999),
    ], $attributes);
}

it('keeps a bot in one tenant at a time and one live Telegram bot per tenant', function () {
    [$a, $b] = [Seed::tenant(), Seed::tenant()];
    Channels::account($a, ['external_account_id' => '7012345678']);

    expect(Seed::sqlState(fn () => Channels::account($b, ['external_account_id' => '7012345678'])))->toBe('23505')
        ->and(Seed::sqlState(fn () => Channels::account($a, ['external_account_id' => '7012345679'])))->toBe('23505')
        // Відключений бот не заважає підключити його в іншому тенанті чи інший бот у тому самому.
        ->and(Seed::sqlState(fn () => Seed::db()->table('channel_accounts')->where('tenant_id', $a)->update(['status' => 'disabled'])))->toBeNull()
        ->and(Seed::sqlState(fn () => Channels::account($b, ['external_account_id' => '7012345678'])))->toBeNull()
        ->and(Seed::sqlState(fn () => Channels::account($a, ['external_account_id' => '7012345679'])))->toBeNull();
});

it('keeps no ciphertext on a disabled account and no SMS accounts', function () {
    $tenant = Seed::tenant();

    expect(Seed::sqlState(fn () => Channels::account($tenant, ['status' => 'disabled', 'credentials' => 'x', 'credentials_fingerprint' => str_repeat('a', 64)])))->toBe('23514')
        ->and(Seed::sqlState(fn () => Channels::account($tenant, ['credentials' => 'x'])))->toBe('23514')
        ->and(Seed::sqlState(fn () => Channels::account($tenant, ['channel' => 'sms'])))->toBe('23514')
        ->and(Seed::sqlState(fn () => Channels::account($tenant, ['webhook_secret_hash' => 'plain-secret'])))->toBe('23514');
});

it('binds an identity to an account of the same tenant and channel and keeps its link and phone consistent', function () {
    [$a, $b] = [Seed::tenant(), Seed::tenant()];
    $telegram = Channels::account($a);
    $viber = Channels::account($a, ['channel' => 'viber']);
    $client = Seed::client($a);
    $insert = fn (array $row) => Seed::sqlState(fn () => Seed::db()->table('channel_identities')->insert($row));

    expect($insert(channelIdentityRow($a, $telegram)))->toBeNull()
        // Акаунт іншого каналу чи іншого тенанта.
        ->and($insert(channelIdentityRow($a, $viber)))->toBe('23503')
        ->and($insert(channelIdentityRow($b, $telegram)))->toBe('23503')
        // Telegram без бота, SMS з ботом.
        ->and($insert(channelIdentityRow($a, null)))->toBe('23514')
        ->and($insert(channelIdentityRow($a, $telegram, ['channel' => 'sms'])))->toBe('23514')
        ->and($insert(channelIdentityRow($a, null, ['channel' => 'sms', 'external_user_id' => '+380671230001'])))->toBeNull()
        // Прив'язка: unlinked — без клієнта, решта — з клієнтом.
        ->and($insert(channelIdentityRow($a, $telegram, ['client_id' => $client])))->toBe('23514')
        ->and($insert(channelIdentityRow($a, $telegram, ['link_status' => 'candidate'])))->toBe('23514')
        ->and($insert(channelIdentityRow($a, $telegram, ['client_id' => $client, 'link_status' => 'verified'])))->toBeNull()
        // Джерело й підтвердження телефону — лише з телефоном.
        ->and($insert(channelIdentityRow($a, $telegram, ['phone_source' => 'typed'])))->toBe('23514')
        ->and($insert(channelIdentityRow($a, $telegram, ['phone_verified_at' => now()])))->toBe('23514');
});

it('lets conversations follow the client of their identity', function () {
    $tenant = Seed::tenant();
    $account = Channels::account($tenant);
    [$first, $second] = [Seed::client($tenant), Seed::client($tenant)];
    $identity = channelIdentityRow($tenant, $account, ['client_id' => $first, 'link_status' => 'by_staff']);
    Seed::db()->table('channel_identities')->insert($identity);
    $conversation = (string) Str::uuid7();
    Seed::db()->table('conversations')->insert(['id' => $conversation, 'tenant_id' => $tenant, 'channel' => 'telegram', 'channel_account_id' => $account,
        'channel_identity_id' => $identity['id'], 'client_id' => $first]);
    $clientOf = fn (): ?string => Seed::db()->table('conversations')->where('id', $conversation)->value('client_id');

    // Під nails_app з RLS — як у роботі.
    app(TenantDb::class)->run($tenant, fn (Connection $db) => $db->table('channel_identities')->where('id', $identity['id'])->update(['client_id' => $second]));
    expect($clientOf())->toBe($second);

    app(TenantDb::class)->run($tenant, fn (Connection $db) => $db->table('channel_identities')->where('id', $identity['id'])->update(['client_id' => null, 'link_status' => 'unlinked']));
    expect($clientOf())->toBeNull()
        // Розмова належить ідентичності того самого каналу.
        ->and(Seed::sqlState(function () use ($tenant, $account) {
            $other = channelIdentityRow($tenant, $account);
            Seed::db()->table('channel_identities')->insert($other);
            Seed::db()->table('conversations')->insert(['tenant_id' => $tenant, 'channel' => 'viber', 'channel_identity_id' => $other['id']]);
        }))->toBe('23503');
});

it('deduplicates inbound events per account and inbound messages per conversation', function () {
    $tenant = Seed::tenant();
    $account = Channels::account($tenant);
    $event = fn (?string $accountId, string $source = 'telegram') => Seed::sqlState(fn () => Seed::db()->table('inbound_events')->insert([
        'tenant_id' => $tenant, 'source' => $source, 'channel_account_id' => $accountId, 'external_event_id' => '42', 'type' => 'message',
    ]));

    expect($event($account))->toBeNull()
        ->and($event($account))->toBe('23505')
        // Без акаунта (TurboSMS) — NULLS NOT DISTINCT: та сама DLR двічі — дублікат.
        ->and($event(null, 'turbosms'))->toBeNull()
        ->and($event(null, 'turbosms'))->toBe('23505');

    $identity = channelIdentityRow($tenant, $account);
    Seed::db()->table('channel_identities')->insert($identity);
    $conversation = (string) Str::uuid7();
    Seed::db()->table('conversations')->insert(['id' => $conversation, 'tenant_id' => $tenant, 'channel' => 'telegram', 'channel_identity_id' => $identity['id']]);
    $message = fn (string $direction, string $author = 'client') => Seed::sqlState(fn () => Seed::db()->table('messages')->insert([
        'tenant_id' => $tenant, 'conversation_id' => $conversation, 'direction' => $direction, 'author_type' => $author, 'external_message_id' => '7',
    ]));

    expect($message('in'))->toBeNull()
        ->and($message('in'))->toBe('23505')
        // Вихідні з тим самим id каналу — не дублікати вхідних; вхідне не від клієнта — помилка.
        ->and($message('out', 'agent'))->toBeNull()
        ->and($message('in', 'staff'))->toBe('23514')
        ->and($message('out', 'client'))->toBe('23514');
});

it('keeps messages without DELETE for the app role', function () {
    $tenant = Seed::tenant();

    expect(Seed::sqlState(fn () => app(TenantDb::class)->run($tenant, fn (Connection $db) => $db->table('messages')->delete())))->toBe('42501');
});

it('routes a webhook only to an account of an active tenant and lists live accounts for the health check', function () {
    [$active, $suspended] = [Seed::tenant(), Seed::tenant(['status' => 'suspended'])];
    $live = Channels::account($active);
    $disabled = Channels::account($active, ['channel' => 'viber', 'status' => 'disabled']);
    $hidden = Channels::account($suspended);
    $route = fn (string $id) => DB::connection(TenantDb::CONNECTION)->selectOne('select * from channel_account_route(?)', [$id]);

    expect((array) $route($live))->toBe(['tenant_id' => $active, 'channel' => 'telegram', 'webhook_secret_hash' => hash('sha256', Channels::SECRET), 'status' => 'active'])
        ->and($route($disabled)->status)->toBe('disabled')
        ->and($route($hidden))->toBeNull()
        ->and($route((string) Str::uuid7()))->toBeNull()
        ->and(array_map(fn ($r) => $r->id, DB::connection(TenantDb::CONNECTION)->select("select * from active_channel_accounts('telegram')")))->toBe([$live])
        ->and(DB::connection(TenantDb::CONNECTION)->select("select * from active_channel_accounts('viber')"))->toBe([]);
});
