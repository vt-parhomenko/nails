<?php

namespace App\Platform\Security\Turnstile;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Серверна перевірка токена Cloudflare Turnstile (арх. 7.9), без стороннього пакета.
 *
 * POST siteverify з secret, response, remoteip та idempotency_key: з тим самим ключем Cloudflare повертає той самий
 * результат, тож повтор запиту з тим самим Idempotency-Key не «спалює» одноразовий токен. Перевіряються success,
 * hostname (config services.turnstile.hostname, за замовчуванням хост PUBLIC_BASE_URL) і action.
 *
 * Тестові ключі Cloudflare (sitekey 1x00000000000000000000AA, secret 1x0000000000000000000000000000000AA) приймають
 * будь-який токен і відповідають hostname = example.com без action, з metadata.result_with_testing_key = true.
 * Така відповідь проходить лише з TURNSTILE_ALLOW_TEST_KEYS=true (dev, CI, тимчасово staging); в іншому разі —
 * Rejected, щоб тестовий ключ не відкрив форму на продакшні.
 *
 * Токен у журнал не пишеться; Cloudflare недоступний — Unavailable (запит не пропускаємо).
 */
final readonly class TurnstileVerifier
{
    public const string SITEVERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /** Найдовший токен за документацією Cloudflare. */
    public const int MAX_TOKEN_LENGTH = 2048;

    public function __construct(
        private HttpFactory $http,
        private LoggerInterface $log,
    ) {}

    public function verify(string $token, string $action, ?string $remoteIp = null, ?string $idempotencyKey = null): TurnstileVerdict
    {
        $secret = config('services.turnstile.secret_key');

        if (! is_string($secret) || $secret === '') {
            $this->log->error('Turnstile secret key is not configured.');

            return TurnstileVerdict::Unavailable;
        }

        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return TurnstileVerdict::Rejected;
        }

        try {
            $response = $this->http->asForm()
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(5)
                ->retry(2, 200, fn (Throwable $e): bool => $e instanceof ConnectionException, throw: false)
                ->post(self::SITEVERIFY_URL, array_filter([
                    'secret' => $secret,
                    'response' => $token,
                    'remoteip' => $remoteIp,
                    'idempotency_key' => $idempotencyKey,
                ], fn (?string $value): bool => $value !== null && $value !== ''));
        } catch (ConnectionException) {
            $this->log->warning('Turnstile siteverify is unreachable.');

            return TurnstileVerdict::Unavailable;
        }

        $data = $response->json();

        if (! $response->successful() || ! is_array($data)) {
            $this->log->warning('Turnstile siteverify failed.', ['status' => $response->status()]);

            return TurnstileVerdict::Unavailable;
        }

        if (($data['success'] ?? false) !== true) {
            $this->log->info('Turnstile token rejected.', ['error_codes' => $data['error-codes'] ?? []]);

            return TurnstileVerdict::Rejected;
        }

        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];

        if (($metadata['result_with_testing_key'] ?? false) === true) {
            if (config('services.turnstile.allow_test_keys') === true) {
                return TurnstileVerdict::Passed;
            }

            $this->log->error('Turnstile answered with a testing key while test keys are not allowed.');

            return TurnstileVerdict::Rejected;
        }

        if (($data['hostname'] ?? null) !== config('services.turnstile.hostname') || ($data['action'] ?? null) !== $action) {
            $this->log->warning('Turnstile token issued for another hostname or action.', [
                'hostname' => $data['hostname'] ?? null,
                'action' => $data['action'] ?? null,
            ]);

            return TurnstileVerdict::Rejected;
        }

        return TurnstileVerdict::Passed;
    }
}
