<?php

use App\Modules\Ops\Console\Commands\DemoSeedCommand;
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
