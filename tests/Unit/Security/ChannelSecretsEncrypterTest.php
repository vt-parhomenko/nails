<?php

use App\Platform\Security\ChannelSecret;
use App\Platform\Security\ChannelSecretsEncrypter;
use App\Platform\Security\ChannelSecretsKeyCheck;
use App\Platform\Security\ChannelSecretUnreadable;
use App\Platform\Security\MissingChannelSecretsKey;
use Illuminate\Config\Repository;
use Illuminate\Support\Str;

/*
 * Шифрування секретів каналів окремим ключем (арх. 13.2.1, задача 2.1.1): AES-256-GCM, шифротекст прив'язаний до id
 * рядка, ротація через попередні ключі, перевірка ключа на старті.
 */

function channelSecretsConfig(?string $key, array $previous = []): Repository
{
    return new Repository(['channels' => ['secrets' => ['key' => $key, 'previous_keys' => $previous]]]);
}

function channelBotToken(): string
{
    return '7012345678:AAH-FakeToken_ForTests-0123456789abcd';
}

function channelSecretsKey(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

it('encrypts a secret so that the ciphertext reveals nothing and decrypts only for its row', function () {
    $encrypter = new ChannelSecretsEncrypter(channelSecretsConfig(channelSecretsKey()));
    $account = (string) Str::uuid7();
    $ciphertext = $encrypter->encrypt($account, new ChannelSecret(channelBotToken()));

    expect($ciphertext)->not->toContain(channelBotToken())
        ->and(base64_decode($ciphertext))->not->toContain('AAH-FakeToken')
        ->and($encrypter->decrypt($account, $ciphertext)->reveal())->toBe(channelBotToken())
        // Новий IV щоразу: той самий секрет — інший шифротекст.
        ->and($encrypter->encrypt($account, new ChannelSecret(channelBotToken())))->not->toBe($ciphertext);

    expect(fn () => $encrypter->decrypt((string) Str::uuid7(), $ciphertext))
        ->toThrow(fn (ChannelSecretUnreadable $e) => expect($e->reason)->toBe(ChannelSecretUnreadable::FOREIGN_ROW)
            ->and($e->getMessage())->not->toContain(channelBotToken()));
});

it('reads secrets of the previous keys and re-encrypts them with the current key', function () {
    [$old, $new] = [channelSecretsKey(), channelSecretsKey()];
    $account = (string) Str::uuid7();
    $legacy = (new ChannelSecretsEncrypter(channelSecretsConfig($old)))->encrypt($account, new ChannelSecret(channelBotToken()));

    $rotating = new ChannelSecretsEncrypter(channelSecretsConfig($new, [$old]));
    $reencrypted = $rotating->reencrypt($account, $legacy);

    expect($rotating->decrypt($account, $legacy)->reveal())->toBe(channelBotToken())
        ->and((new ChannelSecretsEncrypter(channelSecretsConfig($new)))->decrypt($account, $reencrypted)->reveal())->toBe(channelBotToken())
        // Без старого ключа давній шифротекст уже не читається.
        ->and(fn () => (new ChannelSecretsEncrypter(channelSecretsConfig($new)))->decrypt($account, $legacy))
        ->toThrow(ChannelSecretUnreadable::class);
});

it('rejects a broken ciphertext without echoing it', function (string $ciphertext) {
    $encrypter = new ChannelSecretsEncrypter(channelSecretsConfig(channelSecretsKey()));

    expect(fn () => $encrypter->decrypt((string) Str::uuid7(), $ciphertext))
        ->toThrow(fn (ChannelSecretUnreadable $e) => expect($e->reason)->toBe(ChannelSecretUnreadable::INVALID)
            ->and($e->getMessage())->not->toContain($ciphertext));
})->with([
    'not a payload' => ['not-a-ciphertext'],
    'plain token' => [channelBotToken()],
    'json without tag' => [base64_encode('{"iv":"AAAA","value":"BBBB","mac":"","tag":""}')],
]);

it('requires a base64 key of 32 bytes and names the variable without its value', function (?string $key, array $previous, string $message) {
    expect(fn () => ChannelSecretsEncrypter::assertConfigured(channelSecretsConfig($key, $previous)))
        ->toThrow(fn (MissingChannelSecretsKey $e) => expect($e->getMessage())->toContain($message)
            ->and($e->getMessage())->toContain('random_bytes(32)'));
})->with([
    'missing' => [null, [], 'CHANNEL_SECRETS_KEY is not set'],
    'empty' => ['  ', [], 'CHANNEL_SECRETS_KEY is not set'],
    'short' => ['base64:'.base64_encode('short'), [], 'CHANNEL_SECRETS_KEY must contain'],
    'not base64' => ['base64:@@@@', [], 'CHANNEL_SECRETS_KEY must contain'],
]);

it('rejects a broken previous key', function () {
    expect(fn () => ChannelSecretsEncrypter::assertConfigured(channelSecretsConfig(channelSecretsKey(), ['base64:'.base64_encode('short')])))
        ->toThrow(MissingChannelSecretsKey::class, 'CHANNEL_SECRETS_PREVIOUS_KEYS must contain');

    ChannelSecretsEncrypter::assertConfigured(channelSecretsConfig(channelSecretsKey(), [channelSecretsKey()]));
    // Ключ без префікса base64: теж приймається.
    ChannelSecretsEncrypter::assertConfigured(channelSecretsConfig(base64_encode(random_bytes(32))));
    expect(true)->toBeTrue();
});

it('checks the key only in processes that serve requests, jobs or the schedule', function () {
    expect(ChannelSecretsKeyCheck::SERVING_COMMANDS)->toContain('octane:frankenphp', 'horizon', 'horizon:work', 'queue:work', 'schedule:run', 'optimize', 'config:cache')
        ->not->toContain('package:discover', 'migrate', 'key:generate');
});

it('never shows the secret in dumps, JSON or serialized payloads', function () {
    $secret = new ChannelSecret(channelBotToken());

    expect(print_r($secret, true))->not->toContain(channelBotToken())
        ->and(var_export(json_encode(['credentials' => $secret]), true))->not->toContain(channelBotToken())
        ->and($secret->fingerprint())->toBe(hash('sha256', channelBotToken()))
        ->and(fn () => serialize($secret))->toThrow(LogicException::class);
});
