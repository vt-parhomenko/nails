<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Exceptions\AiUnavailable;

/**
 * Через що йдуть виклики (config ai.driver): openrouter — справжній OpenRouter (потрібен OPENROUTER_API_KEY), stub —
 * детермінована заглушка для dev без ключа. Заглушка працює лише в APP_ENV local і testing: на staging і продакшні
 * вона не ввімкнеться навіть помилковим AI_DRIVER=stub.
 */
final class AiDriver
{
    public const string OPENROUTER = 'openrouter';

    public const string STUB = 'stub';

    /**
     * Ім'я провайдера laravel/ai і значення usage_events.provider.
     *
     * @throws AiUnavailable
     */
    public static function current(): string
    {
        if (config('ai.driver') === self::STUB) {
            if (! app()->environment('local', 'testing')) {
                throw new AiUnavailable(AiUnavailable::NOT_CONFIGURED, 'The AI stub driver runs only in the local and testing environments.');
            }

            return self::STUB;
        }

        $key = config('ai.providers.openrouter.key');

        if (! is_string($key) || $key === '') {
            throw new AiUnavailable(AiUnavailable::NOT_CONFIGURED, 'OPENROUTER_API_KEY is not set.');
        }

        return self::OPENROUTER;
    }
}
