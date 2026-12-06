<?php

use App\Modules\Ops\Console\Commands\DemoSeedCommand;
use App\Modules\Ops\Support\DemoAppointments;
use Carbon\CarbonImmutable;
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

it('adds appointments on the nearest working days with only future times', function () {
    // Понеділок 01.02.2027, 11:00 за Києвом: 10:00 уже минуло; субота й неділя — вихідні шаблону пн–пт.
    $this->travelTo(CarbonImmutable::parse('2027-02-01 11:00', 'Europe/Kyiv'));

    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Додано демо-записів на найближчі робочі дні: 8')
        ->assertSuccessful();

    [$gel, $hygienic, $pedicure] = array_column(array_slice(DemoSeedCommand::SERVICES, 0, 3), 'name');
    [$olena, $iryna, $natalia] = array_column(DemoAppointments::CLIENTS, 0);

    expect(demoAppointments())->toBe([
        ['2027-02-01 12:30', $hygienic, $iryna, 'confirmed', 'ops'],
        ['2027-02-01 15:00', $pedicure, $natalia, 'confirmed', 'ops'],
        ['2027-02-02 10:00', $gel, $iryna, 'confirmed', 'ops'],
        ['2027-02-02 12:30', $hygienic, $natalia, 'confirmed', 'ops'],
        ['2027-02-02 15:00', $pedicure, $olena, 'confirmed', 'ops'],
        ['2027-02-03 10:00', $gel, $natalia, 'confirmed', 'ops'],
        ['2027-02-03 12:30', $hygienic, $olena, 'confirmed', 'ops'],
        ['2027-02-03 15:00', $pedicure, $iryna, 'confirmed', 'ops'],
    ])
        ->and(Seed::db()->table('clients')->orderBy('phone_e164')->pluck('phone_e164')->all())
        ->toBe(array_column(DemoAppointments::CLIENTS, 1))
        // Як будь-яка зміна запису: журнал і calendar_version.
        ->and(Seed::db()->table('action_log')->where('operation', 'appointment.create')->where('actor_type', 'ops')->count())->toBe(8)
        ->and((int) Seed::db()->table('tenants')->value('calendar_version'))->toBeGreaterThanOrEqual(8);
});

it('keeps the demo appointments while upcoming ones exist and adds new ones after they pass', function () {
    // П'ятниця 05.02.2027, 16:00: сьогодні вже нічого, далі — понеділок, вівторок, середа.
    $this->travelTo(CarbonImmutable::parse('2027-02-05 16:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])->assertSuccessful();

    expect(array_values(array_unique(array_map(fn (array $a) => substr($a[0], 0, 10), demoAppointments()))))
        ->toBe(['2027-02-08', '2027-02-09', '2027-02-10']);

    // Наступний підйом dev-стека того самого тижня: майбутні записи є — нічого не додається.
    $this->travelTo(CarbonImmutable::parse('2027-02-09 09:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Демо-тенант «demo» уже існує')
        ->expectsOutputToContain('Майбутні записи вже є')
        ->assertSuccessful();

    expect(demoAppointments())->toHaveCount(9);

    // Через тиждень усі минули: нові записи на найближчі дні з тими самими клієнтами.
    $this->travelTo(CarbonImmutable::parse('2027-02-15 08:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])
        ->expectsOutputToContain('Додано демо-записів на найближчі робочі дні: 9')
        ->assertSuccessful();

    expect(demoAppointments())->toHaveCount(18)
        ->and(array_values(array_unique(array_map(fn (array $a) => substr($a[0], 0, 10), array_slice(demoAppointments(), 9)))))
        ->toBe(['2027-02-15', '2027-02-16', '2027-02-17'])
        ->and(Seed::db()->table('clients')->count())->toBe(count(DemoAppointments::CLIENTS));
});

it('adds no appointments without the option', function () {
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567'])->assertSuccessful();

    expect(Seed::db()->table('appointments')->count())->toBe(0)
        ->and(Seed::db()->table('clients')->count())->toBe(0);
});
