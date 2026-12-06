<?php

namespace App\Modules\Identity\Support;

use App\Platform\Support\PhoneNumber;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;

/**
 * Постійний код входу демо-майстра для локальної розробки (ТЗ «Тестовий акаунт для локальної розробки», арх. 14.7):
 * у dev-стеку демо-тенант demo з номером +380501234567 входить кодом 000000 (deploy/env/dev.env), без auth:login-code.
 *
 * Діє лише в оточенні local: умову перевіряє код, тож у production і staging постійний код не ввімкнути нічим, крім
 * зміни APP_ENV (тест LocalLoginCodeTest). Лише для одного номера з auth.login_codes.local.phone; код — 6 цифр.
 */
final readonly class LocalLoginCode
{
    public const string ENVIRONMENT = 'local';

    public function __construct(
        private Application $app,
        private Config $config,
    ) {}

    public function matches(string $phoneE164, string $code): bool
    {
        if (! $this->app->environment(self::ENVIRONMENT)) {
            return false;
        }

        $phone = $this->config->get('auth.login_codes.local.phone');
        $fixed = $this->config->get('auth.login_codes.local.code');

        if (! is_string($phone) || ! is_string($fixed) || preg_match('/^\d{6}$/D', $fixed) !== 1) {
            return false;
        }

        return PhoneNumber::normalizeUaMobile($phone) === $phoneE164 && hash_equals($fixed, $code);
    }
}
