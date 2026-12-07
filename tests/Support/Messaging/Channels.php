<?php

namespace Tests\Support\Messaging;

use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\Schema\Seed;
use Tests\TestCase;

/**
 * Канали в тестах конвеєра (задача 2.1.1): акаунт бота з відомим секретом вебхука, фейковий драйвер telegram
 * (FakeChannelDriver) і доставка JSON-фікстур оновлень Bot API на POST /webhooks/telegram/{account}.
 */
final class Channels
{
    public const string SECRET = 'fake-webhook-secret-0123456789abcdefghijklmnopqrstuvwxyz-ABCDEFGHIJKLM';

    /** Фейковий драйвер telegram; що він «надіслав» і що відповідатиме — SentMessages (одна на тест). */
    public static function useFakeDriver(): SentMessages
    {
        config(['channels.drivers.telegram' => FakeChannelDriver::class]);

        if (! app()->bound(SentMessages::class)) {
            app()->instance(SentMessages::class, new SentMessages);
        }

        return app(SentMessages::class);
    }

    /**
     * Акаунт бота тенанта (через pgsql_migrator): статус active, секрет вебхука — SECRET (у БД лише SHA-256).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function account(string $tenantId, array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        Seed::db()->table('channel_accounts')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenantId,
            'channel' => 'telegram',
            'external_account_id' => (string) random_int(1_000_000_000, 9_999_999_999),
            'username' => 'demo_'.Str::lower(Str::random(6)).'_bot',
            'display_name' => 'AI-помічник майстра',
            'webhook_secret_hash' => hash('sha256', self::SECRET),
            'status' => 'active',
            'connected_at' => now(),
        ], $attributes));

        return $id;
    }

    /**
     * JSON-фікстура оновлення Bot API з підстановками: update_id, from.id/chat.id відправника, текст тощо.
     *
     * @param  array<string, mixed>  $overrides  array_replace_recursive поверх фікстури
     * @return array<string, mixed>
     */
    public static function update(string $fixture, array $overrides = []): array
    {
        $path = __DIR__."/fixtures/telegram/{$fixture}.json";
        $json = file_get_contents($path);

        if ($json === false) {
            throw new RuntimeException("No fixture {$fixture}.");
        }

        /** @var array<string, mixed> $update */
        $update = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        return array_replace_recursive($update, $overrides);
    }

    /**
     * Те саме оновлення від іншого користувача Telegram: from.id (і chat.id, і user_id свого контакту) — $userId.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function from(int $userId, string $fixture, int $updateId, array $overrides = []): array
    {
        $update = self::update($fixture, $overrides);
        $update['update_id'] = $updateId;

        foreach (['message', 'callback_query', 'my_chat_member'] as $key) {
            if (isset($update[$key]) && is_array($update[$key])) {
                $update[$key]['from']['id'] = $userId;

                if (isset($update[$key]['chat'])) {
                    $update[$key]['chat']['id'] = $userId;
                }

                if (isset($update[$key]['contact']) && ($update[$key]['contact']['user_id'] ?? null) === 7770001) {
                    $update[$key]['contact']['user_id'] = $userId;
                }
            }
        }

        return $update;
    }

    /**
     * @param  array<string, mixed>  $update
     */
    public static function deliver(TestCase $test, string $accountId, array $update, ?string $secret = self::SECRET): TestResponse
    {
        app('auth')->forgetGuards();
        $test->flushHeaders();

        return $test->withHeaders($secret === null ? [] : [FakeChannelDriver::SECRET_HEADER => $secret])
            ->postJson("/webhooks/telegram/{$accountId}", $update);
    }
}
