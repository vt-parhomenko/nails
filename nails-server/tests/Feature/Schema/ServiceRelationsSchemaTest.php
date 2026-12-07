<?php

use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Tests\Support\Schema\Seed;

/*
 * Зв'язки послуг (задача 1.2.1, арх. 4.3): service_combo_items, service_addons, staff_services, service_aliases.
 * Обмеження БД, які тримають правила незалежно від коду: складені FK з tenant_id, заборона посилання на себе,
 * невід'ємні перевизначення, формат розмовної назви, RLS для nails_app.
 */

it('links services only within one tenant through composite foreign keys', function () {
    $a = Seed::tenant();
    $b = Seed::tenant();
    $combo = Seed::service($a, 90, ['kind' => 'combo', 'name' => 'Комбо']);
    $own = Seed::service($a);
    $foreign = Seed::service($b);

    $link = fn (string $item) => Seed::db()->table('service_combo_items')->insert([
        'tenant_id' => $a, 'combo_service_id' => $combo, 'item_service_id' => $item,
    ]);

    expect(Seed::sqlState(fn () => $link($own)))->toBeNull()
        // Навіть без RLS (pgsql_migrator) чужу послугу не прив'язати: FK (tenant_id, item_service_id).
        ->and(Seed::sqlState(fn () => $link($foreign)))->toBe('23503')
        ->and(Seed::sqlState(fn () => Seed::db()->table('staff_services')->insert([
            'tenant_id' => $a, 'staff_id' => Seed::staff($b), 'service_id' => $own,
        ])))->toBe('23503');
});

it('forbids a service linking to itself', function () {
    $tenant = Seed::tenant();
    $service = Seed::service($tenant);

    expect(Seed::sqlState(fn () => Seed::db()->table('service_combo_items')->insert([
        'tenant_id' => $tenant, 'combo_service_id' => $service, 'item_service_id' => $service,
    ])))->toBe('23514')
        ->and(Seed::sqlState(fn () => Seed::db()->table('service_addons')->insert([
            'tenant_id' => $tenant, 'service_id' => $service, 'addon_service_id' => $service,
        ])))->toBe('23514');
});

it('keeps staff overrides non-negative and aliases trimmed and short', function (string $table, array $row, ?string $state) {
    $tenant = Seed::tenant();
    $service = Seed::service($tenant);
    $base = ['tenant_id' => $tenant, 'service_id' => $service];

    if ($table === 'staff_services') {
        $base['staff_id'] = Seed::staff($tenant);
    }

    expect(Seed::sqlState(fn () => Seed::db()->table($table)->insert([...$base, ...$row])))->toBe($state);
})->with([
    'override: defaults' => ['staff_services', [], null],
    'override: price and duration' => ['staff_services', ['price_amount' => 0, 'duration_min' => 0, 'is_enabled' => false], null],
    'override: negative price' => ['staff_services', ['price_amount' => -1], '23514'],
    'override: negative duration' => ['staff_services', ['duration_min' => -5], '23514'],
    'alias: ok' => ['service_aliases', ['alias_normalized' => 'манік'], null],
    'alias: empty' => ['service_aliases', ['alias_normalized' => ''], '23514'],
    'alias: untrimmed' => ['service_aliases', ['alias_normalized' => ' манік'], '23514'],
    'alias: too long' => ['service_aliases', ['alias_normalized' => str_repeat('а', 61)], '23514'],
    'alias: unknown source' => ['service_aliases', ['alias_normalized' => 'гель', 'source' => 'agent'], '23514'],
]);

it('hides and protects the relations of another tenant from nails_app', function () {
    $a = Seed::tenant();
    $b = Seed::tenant();
    $serviceB = Seed::service($b);
    $staffB = Seed::staff($b);
    Seed::db()->table('staff_services')->insert(['tenant_id' => $b, 'staff_id' => $staffB, 'service_id' => $serviceB, 'price_amount' => 100]);
    Seed::db()->table('service_aliases')->insert(['tenant_id' => $b, 'service_id' => $serviceB, 'alias_normalized' => 'манік']);

    $result = app(TenantDb::class)->run($a, fn (Connection $db) => [
        'overrides' => $db->table('staff_services')->count(),
        'aliases' => $db->table('service_aliases')->count(),
        'updated' => $db->table('staff_services')->where('staff_id', $staffB)->update(['price_amount' => 1]),
    ]);

    expect($result)->toBe(['overrides' => 0, 'aliases' => 0, 'updated' => 0])
        ->and(Seed::sqlState(fn () => app(TenantDb::class)->run($a, fn (Connection $db) => $db->table('service_aliases')->insert([
            'tenant_id' => $b, 'service_id' => $serviceB, 'alias_normalized' => 'гелька',
        ]))))->toBe('42501');
});
