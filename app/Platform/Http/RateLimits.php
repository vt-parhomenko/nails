<?php

namespace App\Platform\Http;

use App\Platform\Http\Middleware\EnsureIdempotency;
use App\Platform\Support\PhoneNumber;
use App\Platform\Tenancy\Contracts\TokenAuthenticatable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Іменовані ліміти арх. 7.10 (RateLimiter на кеші за замовчуванням — redis-cache; Laravel хешує ключі). Значення —
 * config/api.php; підключаються middleware throttle:<ім'я> у routes/api.php. Ліміт входу майстра (auth-token) —
 * IdentityServiceProvider (1.1.8). Порогів, що стосуються ще не створених маршрутів, тут немає лише для
 * POST /tg/session (етап 2: ключ — tg_user_id з перевіреного initData).
 *
 * - IP — $request->ip(): Caddy бере його з Cf-Connecting-Ip і передає одним X-Forwarded-For (deploy/Caddyfile).
 * - Телефон у ключі — HMAC (APP_KEY) нормалізованого номера: у Redis немає номерів навіть у вигляді md5, який легко
 *   перебрати. Номер, що не розбирається, ліміту на телефон не має: такий запит однаково не пройде валідацію.
 */
final class RateLimits
{
    /** GET доступності й тексту згоди: на IP і тенант (slug). */
    public const string PUBLIC_READS = 'public-reads';

    /** POST запису: на IP (усі спроби) і на телефон (лише створені записи). */
    public const string PUBLIC_BOOKINGS = 'public-bookings';

    /** Керування записом за посиланням /b/{code} і /api/public/v1/b/{code}* (1.3.3): на IP — проти перебору кодів. */
    public const string PUBLIC_MANAGE = 'public-manage';

    /** Увесь API майстра з токеном: на токен. */
    public const string STAFF_API = 'staff-api';

    /** POST /auth/otp (SMS-код входу, етап 2 або раніше з TurboSMS): на телефон і на IP. */
    public const string AUTH_OTP = 'auth-otp';

    /** POST /agent/turns (1.5): на користувача; бюджет кредитів перевіряє окремо Billing (арх. 8.9). */
    public const string AGENT_TURNS = 'agent-turns';

    public static function register(): void
    {
        RateLimiter::for(self::PUBLIC_READS, fn (Request $request): Limit => Limit::perMinute(
            self::int('api.public.reads_per_minute', 60),
        )->by($request->ip().'|'.self::slug($request)));

        RateLimiter::for(self::PUBLIC_BOOKINGS, fn (Request $request): array => self::publicBookings($request));

        RateLimiter::for(self::PUBLIC_MANAGE, fn (Request $request): Limit => Limit::perMinute(
            self::int('api.public.manage_per_minute', 30),
        )->by((string) $request->ip()));

        RateLimiter::for(self::STAFF_API, fn (Request $request): Limit => Limit::perMinute(
            self::int('api.staff.requests_per_minute', 300),
        )->by(self::tokenKey($request)));

        RateLimiter::for(self::AUTH_OTP, fn (Request $request): array => self::authOtp($request));

        RateLimiter::for(self::AGENT_TURNS, fn (Request $request): Limit => Limit::perMinute(
            self::int('api.agent.turns_per_minute', 20),
        )->by(self::userKey($request)));
    }

    /**
     * 5/10 хв на IP рахує всі спроби (зокрема невдалі й повтори), 3/год на телефон — лише створені записи:
     * чужий номер не можна «заблокувати» невдалими спробами, а повтор за Idempotency-Key нового запису не створює.
     *
     * @return list<Limit>
     */
    private static function publicBookings(Request $request): array
    {
        $limits = [Limit::perMinutes(
            self::int('api.public.bookings_window_minutes', 10),
            self::int('api.public.bookings_per_window', 5),
        )->by('ip|'.$request->ip())];

        $phone = self::phoneKey($request->input('phone'));

        if ($phone !== null) {
            $limits[] = Limit::perHour(self::int('api.public.bookings_per_phone_per_hour', 3))
                ->by($phone)
                ->after(fn (Response $response): bool => $response->getStatusCode() === 201
                    && ! $response->headers->has(EnsureIdempotency::REPLAYED_HEADER));
        }

        return $limits;
    }

    /**
     * 1/хв і 5/год на телефон, 20/год на IP (арх. 7.10). Рахуються всі спроби: відповідь однакова (202) і для
     * незареєстрованих номерів, тож результат запиту ліміту не відомий.
     *
     * @return list<Limit>
     */
    private static function authOtp(Request $request): array
    {
        $limits = [Limit::perHour(self::int('api.auth_otp.per_ip_per_hour', 20))->by('ip|'.$request->ip())];
        $phone = self::phoneKey($request->input('phone'));

        if ($phone !== null) {
            $limits[] = Limit::perMinute(self::int('api.auth_otp.per_phone_per_minute', 1))->by('minute|'.$phone);
            $limits[] = Limit::perHour(self::int('api.auth_otp.per_phone_per_hour', 5))->by('hour|'.$phone);
        }

        return $limits;
    }

    private static function phoneKey(mixed $raw): ?string
    {
        $phone = is_string($raw) ? PhoneNumber::normalizeUaMobile($raw) : null;

        return $phone === null ? null : 'phone|'.hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    /**
     * Токен Sanctum поточного запиту (маршрут уже пройшов auth:sanctum); без токена — IP.
     */
    private static function tokenKey(Request $request): string
    {
        $user = self::user($request);
        $token = $user instanceof TokenAuthenticatable ? $user->currentAccessToken() : null;
        $id = $token instanceof Model ? $token->getKey() : null;

        return is_scalar($id) ? 'token|'.$id : 'ip|'.$request->ip();
    }

    private static function userKey(Request $request): string
    {
        $id = self::user($request)?->getAuthIdentifier();

        return is_scalar($id) ? 'user|'.$id : 'ip|'.$request->ip();
    }

    private static function user(Request $request): ?Authenticatable
    {
        // Larastan виводить тип із конфігурації auth (модель модуля Identity), а Platform від модулів не залежить.
        /** @var Authenticatable|null $user */
        $user = $request->user();

        return $user;
    }

    private static function int(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_numeric($value) ? (int) $value : $default;
    }

    private static function slug(Request $request): string
    {
        $slug = $request->route('slug');

        return is_string($slug) ? $slug : '';
    }
}
