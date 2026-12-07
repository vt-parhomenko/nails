<?php

use App\Modules\Messaging\Actions\StoreChannelCredentials;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Models\ChannelAccount;
use App\Platform\Security\ChannelSecret;
use App\Platform\Security\ChannelSecretsEncrypter;
use App\Platform\Security\ChannelSecretUnreadable;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Tests\Support\Messaging\Channels;
use Tests\Support\Schema\Seed;

/*
 * Токени ботів у БД лише зашифрованими (ТЗ, арх. 13.2.1; задача 2.1.1): сирий вміст credentials не містить секрету,
 * шифротекст, скопійований в інший рядок чи тенант, не розшифровується, а після ротації ключа й
 * channels:reencrypt-secrets усі секрети читаються новим ключем — старий можна прибрати.
 */

function storedToken(int $n = 1): string
{
    return "70123456{$n}0:AAH-Stored_Token-For-Tests-{$n}-0123456789abcdef";
}

/**
 * @param  array<string, mixed>  $attributes
 */
function accountWithSecret(string $tenantId, string $token, array $attributes = []): string
{
    // У тенанта лише один живий бот Telegram (арх. 4.7): другий акаунт того самого тенанта — Viber.
    $account = Channels::account($tenantId, $attributes);

    app(TenantDb::class)->run($tenantId, fn (Connection $db) => app(StoreChannelCredentials::class)
        ->handle($db, $tenantId, $account, new ChannelSecret($token), CarbonImmutable::now()));

    return $account;
}

function readToken(string $tenantId, string $accountId): ?string
{
    return app(TenantDb::class)->run($tenantId, fn () => ChannelAccount::query()->findOrFail($accountId)->credentials?->reveal());
}

function rawCredentials(string $accountId): string
{
    return (string) Seed::db()->table('channel_accounts')->where('id', $accountId)->value('credentials');
}

it('stores only ciphertext with the fingerprint and reads the token back through the cast', function () {
    $tenant = Seed::tenant();
    $account = accountWithSecret($tenant, storedToken());
    $row = Seed::db()->table('channel_accounts')->where('id', $account)->first();

    expect(rawCredentials($account))->not->toContain(storedToken())
        ->not->toContain('AAH-Stored')
        ->and(base64_decode(rawCredentials($account)))->not->toContain('AAH-Stored')
        ->and($row->credentials_fingerprint)->toBe(hash('sha256', storedToken()))
        ->and($row->credentials_rotated_at)->not->toBeNull()
        ->and(readToken($tenant, $account))->toBe(storedToken());

    // У серіалізації моделі секрету немає.
    $json = app(TenantDb::class)->run($tenant, fn () => ChannelAccount::query()->findOrFail($account)->toJson());
    expect($json)->not->toContain('AAH-Stored')->not->toContain('"credentials"')->not->toContain('webhook_secret_hash');
});

it('writes the secret through the model only after the row id is known', function () {
    $tenant = Seed::tenant();

    $id = app(TenantDb::class)->run($tenant, function () {
        $account = new ChannelAccount(['channel' => ChannelKind::Telegram, 'external_account_id' => '7012345671']);
        $account->id = (string) Str::uuid7();
        $account->credentials = new ChannelSecret(storedToken());
        $account->credentials_fingerprint = $account->credentials->fingerprint();
        $account->save();

        return $account->id;
    });

    expect(readToken($tenant, $id))->toBe(storedToken())
        ->and(rawCredentials($id))->not->toContain('AAH-Stored')
        ->and(fn () => app(TenantDb::class)->run($tenant, function () {
            $account = new ChannelAccount;
            $account->credentials = new ChannelSecret(storedToken());
        }))->toThrow(LogicException::class, 'The row id must be known before its channel secret');
});

it('does not decrypt a ciphertext copied into another row or tenant', function () {
    [$a, $b] = [Seed::tenant(), Seed::tenant()];
    $source = accountWithSecret($a, storedToken(1));
    $sameTenant = accountWithSecret($a, storedToken(2), ['channel' => 'viber']);
    $otherTenant = accountWithSecret($b, storedToken(3));

    foreach ([$sameTenant, $otherTenant] as $target) {
        Seed::db()->table('channel_accounts')->where('id', $target)->update(['credentials' => rawCredentials($source)]);
    }

    expect(readToken($a, $source))->toBe(storedToken(1))
        ->and(fn () => readToken($a, $sameTenant))->toThrow(fn (ChannelSecretUnreadable $e) => expect($e->reason)->toBe(ChannelSecretUnreadable::FOREIGN_ROW))
        ->and(fn () => readToken($b, $otherTenant))->toThrow(fn (ChannelSecretUnreadable $e) => expect($e->reason)->toBe(ChannelSecretUnreadable::FOREIGN_ROW));
});

it('re-encrypts every secret with the new key so that the old key can be removed', function () {
    $old = (string) config('channels.secrets.key');
    $new = 'base64:'.base64_encode(random_bytes(32));
    [$a, $b] = [Seed::tenant(), Seed::tenant(['status' => 'suspended'])];
    $accounts = [$a => accountWithSecret($a, storedToken(1)), $b => accountWithSecret($b, storedToken(2))];
    $disabled = Channels::account($a, ['status' => 'disabled']);
    $before = array_map(rawCredentials(...), $accounts);

    // 1. Новий ключ — поточний, старий — серед попередніх: усе ще читається.
    config(['channels.secrets.key' => $new, 'channels.secrets.previous_keys' => [$old]]);
    expect(readToken($a, $accounts[$a]))->toBe(storedToken(1));

    // 2. Перешифрування — і призупиненого тенанта теж.
    $this->artisan('channels:reencrypt-secrets')
        ->expectsOutputToContain('Перешифровано поточним ключем секретів каналів: 2')
        ->assertSuccessful();

    // 3. Старий ключ прибрано: усі секрети читаються новим.
    config(['channels.secrets.previous_keys' => []]);

    foreach ($accounts as $tenant => $account) {
        expect(rawCredentials($account))->not->toBe($before[$tenant])->not->toContain('AAH-Stored')
            ->and(readToken($tenant, $account))->toBe($tenant === $a ? storedToken(1) : storedToken(2));
    }

    expect(Seed::db()->table('channel_accounts')->where('id', $disabled)->value('credentials'))->toBeNull()
        // Сам секрет не змінився: відбиток той самий.
        ->and(Seed::db()->table('channel_accounts')->where('id', $accounts[$a])->value('credentials_fingerprint'))->toBe(hash('sha256', storedToken(1)))
        ->and(Seed::db()->table('ops_audit_log')->where('command', 'channels:reencrypt-secrets')->value('exit_code'))->toBe(0);
});

it('reports a secret that no key decrypts and still re-encrypts the rest', function () {
    $tenant = Seed::tenant();
    $good = accountWithSecret($tenant, storedToken(1));
    $lost = accountWithSecret($tenant, storedToken(2), ['channel' => 'viber']);
    $foreignKey = new ChannelSecretsEncrypter(new Repository(['channels' => ['secrets' => [
        'key' => 'base64:'.base64_encode(random_bytes(32)), 'previous_keys' => [],
    ]]]));
    Seed::db()->table('channel_accounts')->where('id', $lost)->update(['credentials' => $foreignKey->encrypt($lost, new ChannelSecret(storedToken(2)))]);
    $lostBefore = rawCredentials($lost);

    $this->artisan('channels:reencrypt-secrets')
        ->expectsOutputToContain($lost)
        ->expectsOutputToContain('Перешифровано поточним ключем секретів каналів: 1')
        ->assertFailed();

    expect(rawCredentials($lost))->toBe($lostBefore)
        ->and(readToken($tenant, $good))->toBe(storedToken(1));
});
