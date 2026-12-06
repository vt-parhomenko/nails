<?php

use App\Modules\Booking\Http\Resources\BookingPageBootstrap;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Приймання зрізу 1.1.11, API-частина сценарію (план, «API-частину сценарію автоматизовано в CI»), одним ланцюжком:
 *
 *   1. оператор створює два тенанти консольною командою (demo:seed — тенант, на сторінку якого можна записатися);
 *   2. клієнт відкриває /{slug}/book, бере з bootstrap послугу, майстра й версію згоди, обирає день і вікно
 *      й записується через публічний API;
 *   3. майстер отримує код (auth:login-code), обмінює його на токен (POST /api/v1/auth/token) і бачить запис
 *      у GET /api/v1/appointments — так його показує екран «Сьогодні» Android-застосунку;
 *   4. майстер другого тенанта цього запису не бачить ні у своєму списку, ні з фільтром за чужим майстром,
 *      а публічний API другого тенанта не приймає послугу першого.
 *
 * Без підмін усередині застосунку: справжні команди, маршрути, middleware, RLS і БД; підмінено лише відповідь
 * Cloudflare Turnstile (siteverify). Браузерну частину (острівець) перевіряє Playwright, застосунок на пристрої — 1.1.9.
 */

beforeEach(function () {
    // Неділя, 12:00 за Києвом: шаблон demo:seed діє з сьогодні, перше вікно — у понеділок 09:00.
    $this->travelTo(CarbonImmutable::parse('2026-12-06 12:00', 'Europe/Kyiv'));
    $this->withoutVite();
    PublicApi::fakeTurnstile();
});

/**
 * Bootstrap-JSON острівця зі сторінки запису.
 *
 * @return array<string, mixed>
 */
function acceptanceBootstrap(TestResponse $page): array
{
    $pattern = '#<script type="application/json" id="'.BookingPageBootstrap::ELEMENT_ID.'">(.*?)</script>#s';
    expect(preg_match($pattern, (string) $page->getContent(), $match))->toBe(1);

    /** @var array<string, mixed> */
    return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Код входу з виводу auth:login-code, як його бачить оператор.
 */
function acceptanceLoginCode(string $phone): string
{
    expect(Artisan::call('auth:login-code', ['phone' => $phone]))->toBe(0);

    return preg_match('/: (\d{6}) \(/u', Artisan::output(), $match) === 1 ? $match[1] : throw new RuntimeException('No login code in the output.');
}

/**
 * Вхід майстра так, як це робить застосунок: код → POST /api/v1/auth/token → Bearer-токен.
 *
 * @return array{token: string, tenant_id: string}
 */
function acceptanceSignIn(object $test, string $phone, string $deviceId): array
{
    $data = $test->withHeader('X-App-Version', '1')
        ->postJson('/api/v1/auth/token', [
            'phone' => $phone,
            'code' => acceptanceLoginCode($phone),
            'device_id' => $deviceId,
            'device_name' => 'Pixel 7',
        ])
        ->assertCreated()
        ->json('data');

    return ['token' => $data['token'], 'tenant_id' => $data['tenant_id']];
}

/**
 * Записи майстра за період (екран «Сьогодні» і свайп між днями).
 *
 * @param  array<string, mixed>  $query
 * @return list<array<string, mixed>>
 */
function acceptanceAppointments(object $test, string $token, array $query): array
{
    // Охоронець Sanctum запам'ятовує користувача між запитами одного тесту.
    app('auth')->forgetGuards();

    return $test->withToken($token)->withHeader('X-App-Version', '1')
        ->getJson('/api/v1/appointments?'.http_build_query($query))
        ->assertOk()
        ->json('data');
}

it('shows a web booking to the master of that tenant and to nobody else', function () {
    // 1. Оператор створює два тенанти.
    $this->artisan('demo:seed', ['--slug' => 'alpha', '--name' => 'Майстер Альфа', '--owner-phone' => '+380501111111'])->assertSuccessful();
    $this->artisan('demo:seed', ['--slug' => 'beta', '--name' => 'Майстер Бета', '--owner-phone' => '+380502222222'])->assertSuccessful();

    expect(Seed::db()->table('ops_audit_log')->where('command', 'demo:seed')->pluck('exit_code')->all())->toBe([0, 0]);

    // 2. Клієнт записується через сторінку тенанта alpha.
    $alpha = acceptanceBootstrap($this->get('/alpha/book')->assertOk());
    $service = $alpha['services'][0];
    $staff = $alpha['staff'][0];
    $api = $alpha['api_url'];

    $days = $this->getJson("{$api}/availability/days?".http_build_query(['service' => $service['id'], 'from' => '2026-12-06', 'to' => '2026-12-20']))
        ->assertOk()->json('data.days');
    expect($days[0])->toBe('2026-12-07');

    $slots = $this->getJson("{$api}/availability/slots?".http_build_query(['service' => $service['id'], 'date' => $days[0]]))
        ->assertOk()->json('data.slots');
    expect($slots[0]['start'])->toBe('2026-12-07T09:00:00+02:00');

    $booking = $this->withHeaders(['Idempotency-Key' => (string) Str::uuid(), 'User-Agent' => 'Mozilla/5.0 (Linux; Android 14; Pixel 7)'])
        ->postJson("{$api}/bookings", [
            'service_id' => $service['id'],
            'staff_id' => $staff['id'],
            'start' => $slots[0]['start'],
            'name' => 'Ірина Приймання',
            'phone' => '067 765 43 21',
            'consent' => ['document_version' => $alpha['consent']['version']],
            'src' => 'link',
            'turnstile_token' => PublicApi::TOKEN,
        ])
        ->assertCreated()
        ->json('data');

    expect($booking)->toMatchArray(['status' => 'confirmed', 'starts_at' => '2026-12-07T09:00:00+02:00']);

    // Другий клієнт тим часом бачить, що це вікно вже зайняте.
    $after = $this->getJson("{$api}/availability/slots?".http_build_query(['service' => $service['id'], 'date' => $days[0]]))->json('data.slots');
    expect(array_column($after, 'start'))->not->toContain('2026-12-07T09:00:00+02:00');

    // 3. Майстер alpha входить кодом і бачить запис на «Сьогодні» (07.12) і в періоді.
    $master = acceptanceSignIn($this, '+380501111111', 'alpha-phone');
    $alphaTenant = Seed::db()->table('tenants')->where('slug', 'alpha')->value('id');
    expect($master['tenant_id'])->toBe($alphaTenant);

    $today = acceptanceAppointments($this, $master['token'], ['from' => '2026-12-07', 'to' => '2026-12-07']);
    expect($today)->toHaveCount(1)
        ->and($today[0])->toMatchArray([
            'staff_id' => $staff['id'],
            'status' => 'confirmed',
            'source' => 'web',
            'starts_at' => '2026-12-07T09:00:00+02:00',
            'ends_at' => $booking['ends_at'],
            'client_name_snapshot' => 'Ірина Приймання',
        ])
        ->and($today[0]['client']['phone'])->toBe('+380677654321')
        ->and($today[0]['items'][0])->toMatchArray(['service_id' => $service['id'], 'name' => $service['name']]);

    $appointmentId = $today[0]['id'];
    expect(array_column(acceptanceAppointments($this, $master['token'], ['from' => '2026-12-06', 'to' => '2026-12-31']), 'id'))->toBe([$appointmentId])
        ->and(acceptanceAppointments($this, $master['token'], ['from' => '2026-12-08', 'to' => '2026-12-08']))->toBe([]);

    // 4. Майстер beta цього запису не бачить — ні у своєму списку, ні з фільтром за майстром alpha.
    $other = acceptanceSignIn($this, '+380502222222', 'beta-phone');
    expect($other['tenant_id'])->not->toBe($alphaTenant)
        ->and(acceptanceAppointments($this, $other['token'], ['from' => '2026-12-06', 'to' => '2026-12-31']))->toBe([])
        ->and(acceptanceAppointments($this, $other['token'], ['from' => '2026-12-06', 'to' => '2026-12-31', 'staff' => $staff['id']]))->toBe([]);

    // Публічний API beta не приймає послугу alpha.
    $this->getJson('/api/public/v1/beta/availability/days?'.http_build_query(['service' => $service['id'], 'from' => '2026-12-06', 'to' => '2026-12-20']))
        ->assertUnprocessable();

    // Токен alpha після всього цього бачить той самий єдиний запис (жодних побічних записів від beta).
    expect(array_column(acceptanceAppointments($this, $master['token'], ['from' => '2026-12-06', 'to' => '2026-12-31']), 'id'))->toBe([$appointmentId]);
});
