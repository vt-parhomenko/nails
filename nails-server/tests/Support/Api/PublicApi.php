<?php

namespace Tests\Support\Api;

use App\Platform\Security\Turnstile\TurnstileVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Schema\Seed;

/**
 * Фікстури публічного API (задача 1.1.6): тенант, на сторінку якого можна записатися, — майстер, основна послуга
 * 60 хв за 500 ₴, правила (auto, без мінімального часу) і тижневий шаблон пн–пт 09:00–18:00 з 2026-01-01,
 * опублікований текст згоди.
 *
 * Час у тестах — понеділок 2026-12-07 08:00 за Києвом (06:00 UTC, узимку UTC+2): MONDAY.
 */
final class PublicApi
{
    public const string TZ = 'Europe/Kyiv';

    /** «Зараз» у тестах: понеділок, 08:00 за Києвом. */
    public const string NOW = '2026-12-07 06:00:00';

    public const string MONDAY = '2026-12-07';

    public const string TUESDAY = '2026-12-08';

    public const string CONSENT_VERSION = '2026-12-06';

    public const string CONSENT_BODY = "Згода для {{tenant_legal_name}}. Політика: {{tenant_privacy_url}}.\n";

    public const string TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';

    /**
     * @param  array<string, mixed>  $tenant  атрибути тенанта
     * @param  array<string, mixed>  $rules  атрибути дефолтного рядка правил
     * @return array{tenant: string, slug: string, staff: string, service: string}
     */
    public static function tenant(array $tenant = [], array $rules = [], bool $withConsent = true): array
    {
        $slug = 'master-'.Str::lower(Str::random(8));
        $tenantId = Seed::tenant(array_merge(['slug' => $slug, 'name' => 'Олена Манікюр'], $tenant));
        $staff = Seed::staff($tenantId, null, ['display_name' => 'Олена']);
        $service = Seed::service($tenantId, 60, ['name' => 'Манікюр з покриттям', 'price_amount' => 50000]);
        Seed::bookingRules($tenantId, $rules);
        Seed::weeklyTemplate($tenantId, $staff, '2026-01-01', null, array_map(
            fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
            [1, 2, 3, 4, 5],
        ));

        if ($withConsent) {
            self::consent();
        }

        return ['tenant' => $tenantId, 'slug' => $slug, 'staff' => $staff, 'service' => $service];
    }

    /**
     * Опублікований текст згоди (глобальний; повторний виклик з тією самою версією нічого не додає).
     */
    public static function consent(string $version = self::CONSENT_VERSION, string $body = self::CONSENT_BODY): string
    {
        $existing = Seed::db()->table('consent_documents')->where('kind', 'pd_consent')->where('version', $version)->value('id');

        if (is_string($existing)) {
            return $existing;
        }

        $id = (string) Str::uuid7();
        Seed::db()->table('consent_documents')->insert([
            'id' => $id,
            'kind' => 'pd_consent',
            'version' => $version,
            'locale' => 'uk',
            'body_md' => $body,
            'sha256' => hash('sha256', $body),
            'published_at' => CarbonImmutable::parse('2026-12-06 00:00:00', 'UTC')->addSeconds(Seed::db()->table('consent_documents')->count()),
        ]);

        return $id;
    }

    /**
     * Тіло POST /bookings на локальний час Києва.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function booking(array $fixture, string $localStart = self::TUESDAY.' 10:00', array $overrides = []): array
    {
        return array_replace([
            'service_id' => $fixture['service'],
            'staff_id' => $fixture['staff'],
            'start' => CarbonImmutable::parse($localStart, self::TZ)->toIso8601String(),
            'name' => 'Ірина',
            'phone' => '067 123 45 67',
            'consent' => ['document_version' => self::CONSENT_VERSION],
            'src' => 'qr',
            'turnstile_token' => self::TOKEN,
        ], $overrides);
    }

    /**
     * Відповідь siteverify для тестових ключів Cloudflare (success, hostname example.com, без action).
     *
     * @param  array<string, mixed>  $body
     */
    public static function fakeTurnstile(array $body = [], int $status = 200): void
    {
        // Свіжа фабрика: заглушки Http::fake() додаються, а не замінюються, тож інакше спрацювала б попередня.
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake([
            TurnstileVerifier::SITEVERIFY_URL => Http::response(array_replace([
                'success' => true,
                'challenge_ts' => '2026-12-07T06:00:00.000Z',
                'hostname' => 'example.com',
                'error-codes' => [],
                'metadata' => ['result_with_testing_key' => true],
            ], $body), $status),
        ]);
    }

    public static function key(): string
    {
        return (string) Str::uuid();
    }
}
