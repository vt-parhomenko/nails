<?php

namespace Tests\Support\Isolation;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;
use Tests\TestCase;

/**
 * Повний тенант для тестів ізоляції (арх. 5.7, задача 1.2.8): студія (власниця й майстриня), у якій кожна тенантна
 * таблиця має рядки. Основу вставляє Seed, решту створюють справжні запити API майстра й публічного API — так
 * журнали, історія записів, ключі ідемпотентності, згоди й склейка такі самі, як у роботі.
 *
 * Дати — відносно справжнього «зараз» у поясі тенанта (Europe/Kyiv): фікстуру будує й тест у процесі, й E2E проти
 * справжнього FrankenPHP, де годинник тесту не діє. Нова тенантна таблиця має отримати тут рядки: інакше впаде
 * тест TenantTablesIsolationTest («fills every tenant table»).
 */
final readonly class TenantFixture
{
    public const string TZ = 'Europe/Kyiv';

    /**
     * @param  array{tenant: string, user: string, staff: string, membership: string, phone: string}  $owner
     * @param  array{tenant: string, user: string, staff: string, membership: string, phone: string}  $master
     */
    private function __construct(
        public string $tenant,
        public string $slug,
        public string $name,
        public array $owner,
        public array $master,
        public string $ownerToken,
        public string $masterToken,
        /** Окремий токен власниці для POST /auth/logout (його відкликає сам запит). */
        public string $logoutToken,
        public string $manicure,
        public string $pedicure,
        public string $design,
        public string $combo,
        /** Живий клієнт (у нього склеєно $mergedClient), з розмовною назвою й ідентичністю каналу. */
        public string $client,
        public string $mergedClient,
        /** Клієнт, створений через POST /clients. */
        public string $apiClient,
        public string $merge,
        public string $exception,
        public string $period,
        /** Записи: майбутні підтверджені власниці й майстрині, виконаний (минулий), скасований, з публічного API. */
        public string $ownerAppointment,
        public string $masterAppointment,
        public string $completedAppointment,
        public string $cancelledAppointment,
        public string $publicAppointment,
        /** Наступний понеділок (Y-m-d) — від нього рахуються дати запитів. */
        public string $monday,
    ) {}

    public static function create(TestCase $test, string $label): self
    {
        $today = CarbonImmutable::now(self::TZ)->startOfDay();
        $monday = $today->next(CarbonImmutable::MONDAY);
        $slug = 'iso-'.Str::lower($label).'-'.Str::lower(Str::random(8));
        $name = "Студія {$label} ".Str::random(6);

        $owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => $slug, 'name' => $name]);
        $tenant = $owner['tenant'];
        $master = MasterApi::member('master', tenantId: $tenant, name: 'Марія');
        $ownerToken = MasterApi::token($owner['user'], $tenant);
        $masterToken = MasterApi::token($master['user'], $tenant);
        $logoutToken = MasterApi::token($owner['user'], $tenant, deviceId: 'device-logout');

        Seed::bookingRules($tenant);
        foreach ([$owner['staff'], $master['staff']] as $staff) {
            Seed::weeklyTemplate($tenant, $staff, $today->subDays(60)->toDateString(), null, array_map(
                fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
                [1, 2, 3, 4, 5],
            ));
        }

        $manicure = Seed::service($tenant, 60, ['name' => 'Манікюр', 'price_amount' => 50000]);
        $pedicure = Seed::service($tenant, 60, ['name' => 'Педикюр', 'price_amount' => 60000]);
        $design = Seed::addon($tenant, [$manicure], 30, ['price_amount' => 10000]);
        $combo = Seed::combo($tenant, [$manicure, $pedicure]);
        Seed::staffService($tenant, $master['staff'], $manicure, 75, 55000);

        $client = Seed::client($tenant, self::phone());
        $mergedClient = Seed::client($tenant, self::phone());
        Seed::db()->table('client_aliases')->insert(['tenant_id' => $tenant, 'client_id' => $client, 'alias_normalized' => 'іра', 'source' => 'manual']);
        Seed::db()->table('channel_identities')->insert([
            'tenant_id' => $tenant,
            'channel' => 'telegram',
            'external_user_id' => (string) random_int(100_000_000, 999_999_999),
            'client_id' => $client,
        ]);
        PublicApi::consent();

        $api = fn (string $method, string $uri, array $body = [], array $headers = []): TestResponse => self::call($test, $ownerToken, $method, $uri, $body, $headers);
        $api('PUT', "/api/v1/services/{$manicure}/aliases", ['aliases' => ['манік']])->assertOk();
        $exception = $api('POST', "/api/v1/staff/{$owner['staff']}/schedule/exceptions", [
            'date_from' => $monday->addDays(2)->toDateString(),
            'mode' => 'replace',
            'intervals' => [['start' => '10:00', 'end' => '16:00']],
        ])->assertCreated()->json('data.id');
        $period = $api('POST', '/api/v1/booking-rules/periods', [
            'date_from' => $monday->addDays(28)->toDateString(),
            'date_to' => $monday->addDays(34)->toDateString(),
            'confirmation_mode' => 'manual',
        ])->assertCreated()->json('data.id');
        $apiClient = $api('POST', '/api/v1/clients', ['display_name' => 'Оксана', 'phone' => self::localPhone()])->assertCreated()->json('data.id');
        $merge = $api('POST', '/api/v1/clients/merge', ['from_client_id' => $mergedClient, 'into_client_id' => $client])->assertCreated()->json('data.id');

        $book = fn (string $token, array $body): string => self::call(
            $test, $token, 'POST', '/api/v1/appointments', $body, ['Idempotency-Key' => (string) Str::uuid()],
        )->assertCreated()->json('data.id');
        $at = fn (CarbonImmutable $day, string $time): string => CarbonImmutable::parse($day->toDateString().' '.$time, self::TZ)->toIso8601String();

        $ownerAppointment = $book($ownerToken, ['client_id' => $client, 'service_id' => $manicure, 'addon_ids' => [$design], 'start' => $at($monday->addDay(), '10:00')]);
        $masterAppointment = $book($masterToken, ['client' => ['name' => 'Тетяна', 'phone' => self::localPhone()], 'service_id' => $manicure, 'start' => $at($monday->addDay(), '10:00')]);
        $completedAppointment = $book($ownerToken, ['client_id' => $apiClient, 'service_id' => $pedicure, 'start' => $at($today->subDays(7), '10:00'), 'outside_hours' => true]);
        $api('POST', "/api/v1/appointments/{$completedAppointment}/complete", ['final_price_amount' => 65000])->assertOk();
        $cancelledAppointment = $book($ownerToken, ['client_id' => $client, 'service_id' => $combo, 'start' => $at($monday->addDays(3), '10:00')]);
        $api('POST', "/api/v1/appointments/{$cancelledAppointment}/cancel", ['reason' => 'client_cancelled'])->assertOk();

        PublicApi::fakeTurnstile();
        app('auth')->forgetGuards();
        $test->flushHeaders();
        $publicAppointment = $test->withHeaders(['Idempotency-Key' => (string) Str::uuid()])->postJson("/api/public/v1/{$slug}/bookings", [
            'service_id' => $manicure,
            'staff_id' => $owner['staff'],
            'start' => $at($monday->addDays(2), '12:00'),
            'name' => 'Ірина',
            'phone' => self::localPhone(),
            'consent' => ['document_version' => PublicApi::CONSENT_VERSION],
            'src' => 'qr',
            'turnstile_token' => PublicApi::TOKEN,
        ])->assertCreated()->json('data.public_id') ?? throw new RuntimeException('Public booking returned no public_id.');
        // Заглушка Turnstile забороняє будь-які інші HTTP-запити; E2E далі ходить у справжній сервер.
        Http::swap(new HttpFactory);

        return new self(
            tenant: $tenant,
            slug: $slug,
            name: $name,
            owner: $owner,
            master: $master,
            ownerToken: $ownerToken,
            masterToken: $masterToken,
            logoutToken: $logoutToken,
            manicure: $manicure,
            pedicure: $pedicure,
            design: $design,
            combo: $combo,
            client: $client,
            mergedClient: $mergedClient,
            apiClient: $apiClient,
            merge: $merge,
            exception: $exception,
            period: $period,
            ownerAppointment: $ownerAppointment,
            masterAppointment: $masterAppointment,
            completedAppointment: $completedAppointment,
            cancelledAppointment: $cancelledAppointment,
            publicAppointment: self::publicAppointmentId($tenant, $publicAppointment),
            monday: $monday->toDateString(),
        );
    }

    /**
     * Запит API майстра з Bearer-токеном у процесі тесту (як у тестах API: без стану автентифікації попереднього запиту).
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function call(TestCase $test, string $token, string $method, string $uri, array $body = [], array $headers = []): TestResponse
    {
        app('auth')->forgetGuards();
        $test->flushHeaders();

        return $test->withToken($token)->withHeaders($headers)->json($method, $uri, $body);
    }

    /** Дата через $days днів від наступного понеділка. */
    public function day(int $days = 0): string
    {
        return CarbonImmutable::parse($this->monday)->addDays($days)->toDateString();
    }

    /** Момент ISO 8601 у поясі тенанта: день від наступного понеділка й час HH:MM. */
    public function at(int $days, string $time): string
    {
        return CarbonImmutable::parse($this->day($days).' '.$time, self::TZ)->toIso8601String();
    }

    /** Мобільний номер E.164, якого ще немає (випадковий). */
    public static function phone(): string
    {
        return '+38067'.random_int(1_000_000, 9_999_999);
    }

    /** Мобільний номер, як його вводять у форму: 067…. */
    public static function localPhone(): string
    {
        return '0'.substr(self::phone(), 4);
    }

    /**
     * Публічна відповідь віддає public_id запису (арх. 4.0), а тестам ізоляції потрібен id.
     */
    private static function publicAppointmentId(string $tenant, string $publicId): string
    {
        $id = Seed::db()->table('appointments')->where('tenant_id', $tenant)->where('public_id', $publicId)->value('id');

        return is_string($id) ? $id : throw new RuntimeException("No appointment with public id {$publicId}.");
    }
}
