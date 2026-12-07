<?php

namespace App\Modules\Identity\Support;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Одноразові коди входу майстра (арх. 7.3): 6 цифр, у сховищі лише HMAC коду (redis-cache, сховище кешу
 * за замовчуванням), строк дії й кількість спроб — config/auth.php, login_codes.
 *
 * Зараз коди видає консоль оператора (auth:login-code), поки TurboSMS не налаштовано; той самий механізм
 * перевірки використає POST /api/v1/auth/token (задача 1.1.8), а потім і SMS-коди.
 *
 * - Новий код для того самого телефону замінює попередній і скидає лічильник спроб.
 * - Кожна перевірка, і вдала, і невдала, рахується як спроба; після max_attempts код знищується.
 * - Код одноразовий: з двох паралельних перевірок правильного коду пройде лише та, що першою видалить ключ.
 * - Лише в оточенні local демо-майстер входить ще й постійним кодом (LocalLoginCode): без спроби й без видачі.
 */
final class LoginCodes
{
    public function __construct(
        private readonly CacheFactory $cache,
        private readonly Config $config,
        private readonly LocalLoginCode $localCode,
    ) {}

    public function issue(string $phoneE164): string
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        $store = $this->store();

        $store->put($this->codeKey($phoneE164), $this->digest($phoneE164, $code), $this->ttlSeconds());
        $store->forget($this->attemptsKey($phoneE164));

        return $code;
    }

    public function verify(string $phoneE164, string $code): bool
    {
        if ($this->localCode->matches($phoneE164, $code)) {
            return true;
        }

        $store = $this->store();
        $codeKey = $this->codeKey($phoneE164);
        $attemptsKey = $this->attemptsKey($phoneE164);

        // Лічильник живе не довше за код: add() ставить строк лише під час створення ключа, increment() його зберігає.
        $store->add($attemptsKey, 0, $this->ttlSeconds());
        $attempts = (int) $store->increment($attemptsKey);

        if ($attempts > $this->maxAttempts()) {
            $store->forget($codeKey);

            return false;
        }

        $expected = $store->get($codeKey);

        if (! is_string($expected) || preg_match('/^\d{6}$/D', $code) !== 1
            || ! hash_equals($expected, $this->digest($phoneE164, $code))) {
            return false;
        }

        if (! $store->forget($codeKey)) {
            return false;
        }

        $store->forget($attemptsKey);

        return true;
    }

    public function ttlMinutes(): int
    {
        return (int) $this->config->get('auth.login_codes.ttl_minutes', 15);
    }

    private function ttlSeconds(): int
    {
        return $this->ttlMinutes() * 60;
    }

    private function maxAttempts(): int
    {
        return (int) $this->config->get('auth.login_codes.max_attempts', 5);
    }

    private function store(): Cache
    {
        return $this->cache->store();
    }

    private function codeKey(string $phoneE164): string
    {
        return 'auth:login-code:'.hash('sha256', $phoneE164);
    }

    private function attemptsKey(string $phoneE164): string
    {
        return 'auth:login-code-attempts:'.hash('sha256', $phoneE164);
    }

    /**
     * HMAC з ключем застосунку: 10^6 варіантів коду інакше перебиралися б офлайн за хешем із Redis.
     */
    private function digest(string $phoneE164, string $code): string
    {
        return hash_hmac('sha256', $phoneE164.'|'.$code, (string) $this->config->get('app.key'));
    }
}
