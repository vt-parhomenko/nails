<?php

use App\Modules\Ops\Console\Commands\DemoSeedCommand;
use App\Modules\Ops\Support\DemoAppointments;
use App\Modules\Ops\Support\DemoStudio;
use Carbon\CarbonImmutable;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * demo:seed (задача 1.1.4): на чистій БД однією командою з'являється тенант, на сторінку якого можна записатися
 * (довідник, згода, тенант, власник, розклад, правила, послуги), а всі виклики зафіксовано в ops_audit_log.
 */

it('creates a bookable demo tenant on a clean database with a single command', function () {
    $this->artisan('demo:seed', ['--owner-phone' => '+380671234567'])
        ->expectsOutputToContain('Демо-тенант «demo» створено')
        ->assertSuccessful();

    $db = Seed::db();
    $tenant = $db->table('tenants')->where('slug', 'demo')->first();
    $staff = $db->table('staff')->where('tenant_id', $tenant->id)->first();
    $services = $db->table('services')->where('tenant_id', $tenant->id)->orderBy('position')->get();

    expect($tenant->status)->toBe('active')
        ->and([$staff->is_active, $staff->is_bookable])->toBe([true, true])
        ->and($db->table('booking_rules')->where('tenant_id', $tenant->id)->whereNull('date_from')->count())->toBe(1)
        ->and($db->table('schedule_template_intervals')->where('tenant_id', $tenant->id)->count())->toBe(5)
        ->and($db->table('tenant_memberships')->where('tenant_id', $tenant->id)->value('role'))->toBe('owner')
        ->and($db->table('consent_documents')->where('kind', 'pd_consent')->where('locale', 'uk')->count())->toBe(1)
        ->and($db->table('catalog_services')->where('is_active', true)->count())->toBe(63)
        ->and($services->map(fn (object $s) => [$s->name, $s->duration_min, $s->price_amount, $s->is_active, $s->is_bookable_online])->all())
        ->toBe(array_map(fn (array $s) => [$s['name'], $s['duration'], $s['price'], true, true], DemoSeedCommand::SERVICES))
        ->and($services->whereNotNull('catalog_service_id')->count())->toBe(3)
        ->and($services->firstWhere('catalog_service_id', null)->catalog_category_id)->toBeNull();

    // Кожен виклик — свій рядок: сама команда й вкладені catalog:seed, names:seed і consent:publish.
    expect($db->table('ops_audit_log')->orderBy('id')->get()->map(fn (object $e) => [$e->command, $e->exit_code])->all())->toBe([
        ['demo:seed', 0],
        ['catalog:seed', 0],
        ['names:seed', 0],
        ['consent:publish', 0],
    ]);
});

it('changes nothing when run again', function () {
    $this->artisan('demo:seed', ['--owner-phone' => '+380671234567'])->assertSuccessful();

    $this->artisan('demo:seed', ['--owner-phone' => '+380671234567'])
        ->expectsOutputToContain('Демо-тенант «demo» уже існує')
        ->assertSuccessful();

    $db = Seed::db();

    expect($db->table('tenants')->count())->toBe(1)
        ->and($db->table('services')->count())->toBe(count(DemoSeedCommand::SERVICES))
        ->and($db->table('consent_documents')->count())->toBe(1)
        ->and($db->table('catalog_services')->count())->toBe(63);
});

it('refuses to run in production', function () {
    $this->app['env'] = 'production';

    $this->artisan('demo:seed', ['--owner-phone' => '+380671234567'])
        ->expectsOutputToContain('не створюється в production')
        ->assertFailed();

    expect(Seed::db()->table('tenants')->count())->toBe(0)
        ->and(Seed::db()->table('ops_audit_log')->value('exit_code'))->toBe(1);
});

it('requires a valid owner phone', function () {
    $this->artisan('demo:seed')->expectsOutputToContain('українським мобільним номером')->assertFailed();

    expect(Seed::db()->table('catalog_services')->count())->toBe(0);
});

/*
 * --studio (задача 1.3.2): демо-студія для E2E студії (tests/e2e/studio.spec.ts) — два майстри з різними цінами, комбо зі
 * знижкою, додаткові послуги, «будь-який вільний майстер», публічні контакти й клієнт у чорному списку.
 */

it('creates the demo studio the studio E2E relies on', function () {
    $this->artisan('demo:seed', ['--studio' => true, '--slug' => 'demo-studio', '--name' => 'Демо-студія', '--owner-phone' => '+380501234568'])
        ->expectsOutputToContain('Демо-студію «demo-studio» створено')
        ->assertSuccessful();

    $db = Seed::db();
    $tenant = $db->table('tenants')->where('slug', 'demo-studio')->sole();
    $staff = $db->table('staff')->where('tenant_id', $tenant->id)->orderBy('position')->get();
    $services = $db->table('services')->where('tenant_id', $tenant->id)->get()->keyBy('name');
    $id = fn (string $key): string => $services[DemoStudio::SERVICES[$key]['name']]->id;
    $master = $staff[1]->id;

    expect($tenant->mode)->toBe('studio')
        ->and(json_decode((string) $tenant->contacts, true))->toMatchArray(['phone_public' => '+380501234568', 'instagram_username' => DemoStudio::INSTAGRAM])
        ->and($staff->map(fn (object $s) => [$s->display_name, $s->is_bookable])->all())->toBe([[DemoStudio::OWNER_NAME, true], [DemoStudio::MASTER_NAME, true]])
        ->and($db->table('schedule_template_intervals')->where('tenant_id', $tenant->id)->count())->toBe(10)
        ->and($db->table('booking_rules')->where('tenant_id', $tenant->id)->whereNull('date_from')->value('allow_any_staff'))->toBeTrue()
        ->and($services->map(fn (object $s) => [$s->kind, $s->duration_min, $s->price_amount])->all())->toEqual(array_combine(
            array_column(DemoStudio::SERVICES, 'name'),
            array_map(fn (array $s) => [$s['kind']->value, $s['duration'], $s['price']], array_values(DemoStudio::SERVICES)),
        ))
        ->and($db->table('service_combo_items')->where('combo_service_id', $id('combo'))->orderBy('position')->pluck('item_service_id')->all())->toBe([$id('manicure'), $id('pedicure')])
        ->and($db->table('service_addons')->where('service_id', $id('manicure'))->orderBy('position')->pluck('addon_service_id')->all())->toBe([$id('french'), $id('removal')])
        ->and($db->table('service_addons')->where('service_id', $id('combo'))->pluck('addon_service_id')->all())->toBe([$id('french')])
        ->and($db->table('staff_services')->where('staff_id', $master)->orderBy('is_enabled')->get(['service_id', 'is_enabled', 'price_amount'])->map(fn ($r) => (array) $r)->all())->toBe([
            ['service_id' => $id('pedicure'), 'is_enabled' => false, 'price_amount' => null],
            ['service_id' => $id('manicure'), 'is_enabled' => true, 'price_amount' => DemoStudio::MASTER_MANICURE_PRICE],
        ])
        ->and($db->table('clients')->where('tenant_id', $tenant->id)->where('phone_e164', DemoStudio::BLOCKED_CLIENT_PHONE)->value('blocked_at'))->not->toBeNull();

    // Сторінка запису пропонує «будь-якого вільного», а клієнт із чорного списку отримує «зв'яжіться з майстром».
    CarbonImmutable::setTestNow(CarbonImmutable::now()->next('Monday')->setTime(6, 0));
    PublicApi::fakeTurnstile();
    $this->withoutVite();
    $page = $this->get('/demo-studio/book')->assertOk();
    $date = CarbonImmutable::now('Europe/Kyiv')->addDay()->toDateString();

    expect((string) $page->getContent())->toContain('"any_staff":true');
    $this->getJson("/api/public/v1/demo-studio/availability/slots?service={$id('combo')}&date={$date}")->assertOk()
        ->assertJsonPath('data.staff_id', null)
        ->assertJsonPath('data.price_amount', 135000)
        ->assertJsonCount(2, 'data.slots');
    $this->withHeader('Idempotency-Key', PublicApi::key())->postJson('/api/public/v1/demo-studio/bookings', [
        'service_id' => $id('manicure'), 'staff_id' => null, 'start' => "{$date}T14:00:00+02:00", 'name' => 'Тест', 'phone' => DemoStudio::BLOCKED_CLIENT_PHONE,
        'consent' => ['document_version' => $db->table('consent_documents')->value('version')], 'turnstile_token' => PublicApi::TOKEN,
    ])->assertUnprocessable()->assertJsonPath('code', 'contact_master')->assertJsonPath('contacts.instagram.username', DemoStudio::INSTAGRAM);
    CarbonImmutable::setTestNow();

    $this->artisan('demo:seed', ['--studio' => true, '--slug' => 'demo-studio', '--owner-phone' => '+380501234568'])
        ->expectsOutputToContain('уже існує')
        ->assertSuccessful();
    expect($db->table('staff')->where('tenant_id', $tenant->id)->count())->toBe(2);
});

/*
 * --appointments (ТЗ «Тестовий акаунт для локальної розробки»): так його запускає сервіс setup dev-стека щоразу,
 * тож команда має бути ідемпотентною й для наявного тенанта.
 */

/**
 * Записи демо-тенанта в поясі Києва: [дата час, послуга, клієнт, статус, хто створив].
 *
 * @return list<array{string, string, string, string, string}>
 */
function demoAppointments(): array
{
    return Seed::db()->table('appointments')
        ->join('appointment_items', fn ($join) => $join->on('appointment_items.appointment_id', '=', 'appointments.id')->where('appointment_items.position', 0))
        ->join('services', 'services.id', '=', 'appointment_items.service_id')
        ->join('clients', 'clients.id', '=', 'appointments.client_id')
        ->orderBy('appointments.starts_at')
        ->get(['appointments.starts_at', 'services.name', 'clients.display_name', 'appointments.status', 'appointments.created_by_type'])
        ->map(fn (object $a): array => [
            CarbonImmutable::parse($a->starts_at)->setTimezone('Europe/Kyiv')->format('Y-m-d H:i'),
            $a->name,
            $a->display_name,
            $a->status,
            $a->created_by_type,
        ])
        ->all();
}

it('adds appointments on the nearest working days with only future times and past visits of the clients', function () {
    // Понеділок 01.02.2027, 11:00 за Києвом: 09:30 уже минуло; субота й неділя — вихідні шаблону пн–пт.
    $this->travelTo(CarbonImmutable::parse('2027-02-01 11:00', 'Europe/Kyiv'));

    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Додано демо-записів (на найближчі робочі дні й минулі візити клієнток): 12')
        ->assertSuccessful();

    [$gel, $hygienic, $pedicure] = array_column(array_slice(DemoSeedCommand::SERVICES, 0, 3), 'name');
    [$olena, $iryna, $natalia] = array_column(DemoAppointments::CLIENTS, 0);

    expect(demoAppointments())->toBe([
        // Минулі візити (графік діє з дня створення тенанта — внесено «поза графіком»): останні послуги Олени для
        // «запиши Лену» і Надія, яка «вже була», для заміни запису на заглушці AI.
        ['2027-01-11 11:00', $gel, $olena, 'completed', 'ops'],
        ['2027-01-18 15:00', $pedicure, $iryna, 'completed', 'ops'],
        ['2027-01-22 12:00', $hygienic, 'Надія Демо', 'completed', 'ops'],
        ['2027-01-25 11:00', $hygienic, $olena, 'completed', 'ops'],
        // 15:00 вільна щодня — для «запиши Лену на 15:00»; 12:00 зайнята — для «завтра на дванадцяту відміна».
        ['2027-02-01 12:00', $gel, $iryna, 'confirmed', 'ops'],
        ['2027-02-01 17:00', $hygienic, $natalia, 'confirmed', 'ops'],
        ['2027-02-02 09:30', $pedicure, $iryna, 'confirmed', 'ops'],
        ['2027-02-02 12:00', $gel, $natalia, 'confirmed', 'ops'],
        ['2027-02-02 17:00', $hygienic, $olena, 'confirmed', 'ops'],
        ['2027-02-03 09:30', $pedicure, $natalia, 'confirmed', 'ops'],
        ['2027-02-03 12:00', $gel, $olena, 'confirmed', 'ops'],
        ['2027-02-03 17:00', $hygienic, $iryna, 'confirmed', 'ops'],
    ])
        ->and(Seed::db()->table('clients')->orderBy('phone_e164')->get(['phone_e164', 'completed_visits_count'])->map(fn (object $c): array => [$c->phone_e164, $c->completed_visits_count])->all())
        ->toBe([['+380670000001', 2], ['+380670000002', 1], ['+380670000003', 0], ['+380670000004', 1]])
        // Як будь-яка зміна запису: журнал і calendar_version.
        ->and(Seed::db()->table('action_log')->where('operation', 'appointment.create')->where('actor_type', 'ops')->count())->toBe(12)
        ->and(Seed::db()->table('action_log')->where('operation', 'appointment.complete')->where('actor_type', 'ops')->count())->toBe(4)
        ->and((int) Seed::db()->table('tenants')->value('calendar_version'))->toBeGreaterThanOrEqual(16);
});

it('tops up the nearest days without appointments on each run and never duplicates', function () {
    $upcomingDays = fn (): array => array_values(array_unique(array_map(fn (array $a) => substr($a[0], 0, 10), array_filter(demoAppointments(), fn (array $a) => $a[3] === 'confirmed'))));

    // П'ятниця 05.02.2027, 18:00: сьогодні вже нічого, далі — понеділок, вівторок, середа.
    $this->travelTo(CarbonImmutable::parse('2027-02-05 18:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])->assertSuccessful();

    expect($upcomingDays())->toBe(['2027-02-08', '2027-02-09', '2027-02-10'])
        ->and(demoAppointments())->toHaveCount(13);

    // Наступний підйом dev-стека у вівторок: вівторок і середа мають записи, четвер доповнено — «завтра» є що скасувати.
    $this->travelTo(CarbonImmutable::parse('2027-02-09 09:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Демо-тенант «demo» уже існує')
        ->expectsOutputToContain('Додано демо-записів (на найближчі робочі дні й минулі візити клієнток): 3')
        ->assertSuccessful();

    expect($upcomingDays())->toBe(['2027-02-08', '2027-02-09', '2027-02-10', '2027-02-11']);

    // Ще раз того самого дня: нічого не додається, минулі візити не дублюються.
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Демо-записи на найближчі дні й минулі візити вже є')
        ->assertSuccessful();

    expect(demoAppointments())->toHaveCount(16);

    // Через тиждень усі минули: нові записи на найближчі дні з тими самими клієнтами.
    $this->travelTo(CarbonImmutable::parse('2027-02-15 08:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Додано демо-записів (на найближчі робочі дні й минулі візити клієнток): 9')
        ->assertSuccessful();

    expect(demoAppointments())->toHaveCount(25)
        ->and(array_slice($upcomingDays(), -3))->toBe(['2027-02-15', '2027-02-16', '2027-02-17'])
        ->and(Seed::db()->table('appointments')->where('status', 'completed')->count())->toBe(count(DemoAppointments::PAST_VISITS))
        ->and(Seed::db()->table('clients')->count())->toBe(count(DemoAppointments::CLIENTS) + 1);
});

it('adds no appointments without the option', function () {
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567'])->assertSuccessful();

    expect(Seed::db()->table('appointments')->count())->toBe(0)
        ->and(Seed::db()->table('clients')->count())->toBe(0);
});
