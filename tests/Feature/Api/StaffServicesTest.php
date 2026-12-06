<?php

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\EdgeCache\PurgeEdgeCache;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Послуги майстра студії (задача 1.2.1, арх. 4.3, 6.1): GET/PUT /staff/{id}/services. Нова послуга вмикається всім
 * майстрам; перевизначення ціни й тривалості змінює serviceSpec (вікна, ціну на сторінці запису й у записі);
 * послуга, якої майстер не виконує, йому не пропонується.
 *
 * Студія: майстриня «Олена» (без користувача, приймає онлайн-запис, з PublicApi::tenant()), власниця й майстриня
 * «Ірина» з членствами; у всіх трьох — шаблон пн–пт 09:00–18:00.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();

    $this->fixture = PublicApi::tenant(['mode' => 'studio']);
    $this->owner = MasterApi::member('owner', tenantId: $this->fixture['tenant'], name: 'Власниця');
    $this->master = MasterApi::member('master', tenantId: $this->fixture['tenant'], name: 'Ірина');
    Seed::weeklyTemplate($this->fixture['tenant'], $this->master['staff'], '2026-01-01', null, array_map(
        fn (int $weekday) => [$weekday, '09:00', '18:00', 'work'],
        [1, 2, 3, 4, 5],
    ));
    $this->token = MasterApi::token($this->owner['user'], $this->fixture['tenant']);
    $this->masterToken = MasterApi::token($this->master['user'], $this->fixture['tenant']);
});

/**
 * @param  list<array<string, mixed>>  $services
 */
function putStaffServices(object $test, string $staffId, array $services, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->putJson("/api/v1/staff/{$staffId}/services", ['services' => $services]);
}

function getStaffServices(object $test, string $staffId, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->getJson("/api/v1/staff/{$staffId}/services");
}

function publicSlots(object $test, string $serviceId, string $staffId): TestResponse
{
    return $test->getJson("/api/public/v1/{$test->fixture['slug']}/availability/slots?".http_build_query([
        'service' => $serviceId, 'staff' => $staffId, 'date' => PublicApi::TUESDAY,
    ]));
}

/**
 * @return list<string>
 */
function slotStarts(TestResponse $response): array
{
    return array_map(fn (array $slot) => substr($slot['start'], 11, 5), $response->json('data.slots'));
}

it('enables a new studio service for every master, including ones added later', function () {
    app('auth')->forgetGuards();
    $service = $this->withToken($this->token)->postJson('/api/v1/services', ['name' => 'Педикюр', 'duration_min' => 90, 'price_amount' => 70000])
        ->assertCreated()->json('data.id');
    $later = Seed::staff($this->fixture['tenant'], null, ['display_name' => 'Нова майстриня']);

    foreach ([$this->fixture['staff'], $this->owner['staff'], $this->master['staff'], $later] as $staffId) {
        getStaffServices($this, $staffId)
            ->assertOk()
            ->assertJsonFragment(['service_id' => $service, 'is_enabled' => true, 'price_amount' => null, 'duration_min' => null]);
    }

    publicSlots($this, $service, $this->master['staff'])->assertOk()->assertJsonPath('data.duration_min', 90);
    expect(Seed::db()->table('staff_services')->count())->toBe(0);
});

it('applies the staff price and duration to serviceSpec: windows, slot price and the booked appointment', function () {
    putStaffServices($this, $this->master['staff'], [
        ['service_id' => $this->fixture['service'], 'price_amount' => 70000, 'duration_min' => 90],
    ])
        ->assertOk()
        ->assertJsonPath('data.0', ['service_id' => $this->fixture['service'], 'is_enabled' => true, 'price_amount' => 70000, 'duration_min' => 90]);

    $master = publicSlots($this, $this->fixture['service'], $this->master['staff'])
        ->assertOk()
        ->assertJsonPath('data.duration_min', 90)
        ->assertJsonPath('data.price_amount', 70000);
    expect(slotStarts($master))->toBe(['09:00', '10:30', '12:00', '13:30', '15:00', '16:30']);

    // Інші майстри — за послугою: 60 хв, 500 ₴.
    $olena = publicSlots($this, $this->fixture['service'], $this->fixture['staff'])
        ->assertOk()
        ->assertJsonPath('data.duration_min', 60)
        ->assertJsonPath('data.price_amount', 50000);
    expect(slotStarts($olena))->toHaveCount(9);

    // Сам рушій: spec майстра з перевизначенням.
    $days = app(TenantDb::class)->run($this->fixture['tenant'], fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
        staffId: $this->master['staff'],
        serviceId: $this->fixture['service'],
        from: PublicApi::TUESDAY,
        to: PublicApi::TUESDAY,
        audience: Audience::Staff,
        now: CarbonImmutable::now(),
    )));
    $spec = $days[0]->specs[$this->master['staff']];
    expect([$spec->durationMin, $spec->priceAmount])->toBe([90, 70000]);

    $this->postJson("/api/public/v1/{$this->fixture['slug']}/bookings", PublicApi::booking(
        ['service' => $this->fixture['service'], 'staff' => $this->master['staff']],
        PublicApi::TUESDAY.' 10:30',
    ), ['Idempotency-Key' => PublicApi::key()])
        ->assertCreated()
        ->assertJsonPath('data.total_duration_min', 90)
        ->assertJsonPath('data.total_price_amount', 70000)
        ->assertJsonPath('data.ends_at', '2026-12-08T12:00:00+02:00');

    expect(Seed::db()->table('appointment_items')->sole())
        ->duration_min->toBe(90)
        ->price_amount->toBe(70000);
});

it('does not offer a service to a master who does not perform it', function () {
    putStaffServices($this, $this->fixture['staff'], [['service_id' => $this->fixture['service'], 'is_enabled' => false]])
        ->assertOk()
        ->assertJsonPath('data.0.is_enabled', false);

    publicSlots($this, $this->fixture['service'], $this->fixture['staff'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['staff']);

    $this->postJson("/api/public/v1/{$this->fixture['slug']}/bookings", PublicApi::booking($this->fixture), ['Idempotency-Key' => PublicApi::key()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['staff_id']);

    $days = app(TenantDb::class)->run($this->fixture['tenant'], fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
        staffId: $this->fixture['staff'],
        serviceId: $this->fixture['service'],
        from: PublicApi::TUESDAY,
        to: PublicApi::TUESDAY,
        audience: Audience::Staff,
        now: CarbonImmutable::now(),
    )));
    expect($days)->toBe([]);
});

it('replaces the settings: unlisted services go back to the defaults', function () {
    $pedicure = Seed::service($this->fixture['tenant'], 90, ['name' => 'Педикюр', 'position' => 2]);
    $calendar = (int) Seed::db()->table('tenants')->where('id', $this->fixture['tenant'])->value('calendar_version');

    putStaffServices($this, $this->master['staff'], [
        ['service_id' => $this->fixture['service'], 'price_amount' => 60000],
        ['service_id' => $pedicure, 'is_enabled' => false],
    ])->assertOk();

    putStaffServices($this, $this->master['staff'], [
        ['service_id' => $pedicure, 'is_enabled' => true, 'duration_min' => 120],
        // Типове значення не зберігається.
        ['service_id' => $this->fixture['service'], 'is_enabled' => true, 'price_amount' => null, 'duration_min' => null],
    ])
        ->assertOk()
        ->assertExactJson(['data' => [
            ['service_id' => $this->fixture['service'], 'is_enabled' => true, 'price_amount' => null, 'duration_min' => null],
            ['service_id' => $pedicure, 'is_enabled' => true, 'price_amount' => null, 'duration_min' => 120],
        ]]);

    expect(Seed::db()->table('staff_services')->get(['service_id', 'duration_min'])->map(fn (object $r) => [$r->service_id, $r->duration_min])->all())
        ->toBe([[$pedicure, 120]])
        ->and((int) Seed::db()->table('tenants')->where('id', $this->fixture['tenant'])->value('calendar_version'))->toBe($calendar + 2);

    $logs = Seed::db()->table('action_log')->where('operation', 'staff_services.update')->orderBy('id')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs[1]->entity_id)->toBe($this->master['staff'])
        // jsonb переставляє ключі, тож порівняння без порядку.
        ->and(json_decode((string) $logs[1]->before, true))->toEqual([
            $this->fixture['service'] => ['is_enabled' => true, 'price_amount' => 60000, 'duration_min' => null],
            $pedicure => ['is_enabled' => false, 'price_amount' => null, 'duration_min' => null],
        ])
        ->and(json_decode((string) $logs[1]->after, true))->toEqual([
            $pedicure => ['is_enabled' => true, 'price_amount' => null, 'duration_min' => 120],
        ]);

    Queue::assertPushed(PurgeEdgeCache::class, 2);

    // Повтор того самого — нічого не пише.
    putStaffServices($this, $this->master['staff'], [['service_id' => $pedicure, 'duration_min' => 120]])->assertOk();
    expect(Seed::db()->table('action_log')->where('operation', 'staff_services.update')->count())->toBe(2);
});

it('validates the settings', function (Closure $services, array $errors) {
    putStaffServices($this, $this->master['staff'], $services($this))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errors);

    expect(Seed::db()->table('staff_services')->count())->toBe(0);
})->with([
    'unknown service' => [fn () => [['service_id' => (string) Str::uuid7()]], ['services.0.service_id']],
    'service of another tenant' => [fn () => [['service_id' => Seed::service(Seed::tenant())]], ['services.0.service_id']],
    'duplicate service' => [fn ($t) => [['service_id' => $t->fixture['service']], ['service_id' => $t->fixture['service'], 'is_enabled' => false]], ['services.1.service_id']],
    'zero duration of a main service' => [fn ($t) => [['service_id' => $t->fixture['service'], 'duration_min' => 0]], ['services.0.duration_min']],
    'negative price' => [fn ($t) => [['service_id' => $t->fixture['service'], 'price_amount' => -1]], ['services.0.price_amount']],
    'unknown key' => [fn ($t) => [['service_id' => $t->fixture['service'], 'buffer_after_min' => 5]], ['services.0']],
]);

it('lets the owner change any master, and a master only see their own settings', function () {
    getStaffServices($this, $this->master['staff'], $this->masterToken)->assertOk()->assertJsonCount(1, 'data');
    getStaffServices($this, $this->fixture['staff'], $this->masterToken)->assertForbidden();
    putStaffServices($this, $this->master['staff'], [['service_id' => $this->fixture['service'], 'price_amount' => 1]], $this->masterToken)
        ->assertForbidden();

    getStaffServices($this, (string) Str::uuid7())->assertNotFound();
    getStaffServices($this, Seed::staff(Seed::tenant()))->assertNotFound();
    putStaffServices($this, Seed::staff(Seed::tenant()), [])->assertNotFound();
    getStaffServices($this, 'not-a-uuid')->assertNotFound();

    expect(Seed::db()->table('staff_services')->count())->toBe(0);
});
