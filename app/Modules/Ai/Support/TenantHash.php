<?php

namespace App\Modules\Ai\Support;

/**
 * Поле user запиту OpenRouter (арх. 8.2): стабільний HMAC тенанта без ПД — ізоляція зловживань у провайдера і групування
 * в журналах OpenRouter. Ключ — ai.user_hash_key або APP_KEY.
 */
final class TenantHash
{
    public static function of(string $tenantId): string
    {
        $key = config()->string('ai.user_hash_key', '');

        return 't_'.substr(hash_hmac('sha256', "openrouter-user:{$tenantId}", $key !== '' ? $key : config()->string('app.key')), 0, 32);
    }
}
