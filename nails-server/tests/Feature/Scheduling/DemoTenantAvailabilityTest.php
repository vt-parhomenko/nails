<?php

use App\Modules\Scheduling\Availability\AvailabilityEngine;
use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Tests\Support\Schema\Seed;

/*
 * Наскрізно для зрізу (1.1.4 + 1.1.5): тенант, створений demo:seed зі стартовими правилами й шаблоном,
 * справді має вільні вікна для клієнта.
 */

it('gives the demo tenant free client slots with the default rules', function () {
    // Неділя 31.01.2027, 12:00 за Києвом: шаблон діє з сьогодні, понеділок — у межах горизонту.
    $this->travelTo(CarbonImmutable::parse('2027-01-31 12:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380671234567'])->assertSuccessful();

    $db = Seed::db();
    $tenant = (string) $db->table('tenants')->where('slug', 'demo')->value('id');
    $staff = (string) $db->table('staff')->where('tenant_id', $tenant)->value('id');
    $gelPolish = (string) $db->table('services')->where('tenant_id', $tenant)->where('position', 1)->value('id');

    $days = app(TenantDb::class)->run($tenant, fn () => app(AvailabilityEngine::class)->slots(new AvailabilityQuery(
        staffId: $staff,
        serviceId: $gelPolish,
        from: '2027-01-31',
        to: '2027-02-06',
        audience: Audience::Client,
        now: CarbonImmutable::now(),
    )));

    $local = [];

    foreach ($days as $day) {
        $local[$day->date] = array_map(fn (CarbonImmutable $t) => $t->setTimezone('Europe/Kyiv')->format('H:i'), $day->starts());
    }

    // Манікюр із гель-лаком: 90 хв + 15 хв перерви після нього; пн–пт 09:00–18:00; вихідні порожні. Стартові правила
    // вмикають ущільнення з N = 3 (CreateDefaultBookingRules), тож у порожній день клієнт бачить перші три вікна.
    expect($local)->toBe([
        '2027-01-31' => [],
        '2027-02-01' => ['09:00', '10:45', '12:30'],
        '2027-02-02' => ['09:00', '10:45', '12:30'],
        '2027-02-03' => ['09:00', '10:45', '12:30'],
        '2027-02-04' => ['09:00', '10:45', '12:30'],
        '2027-02-05' => ['09:00', '10:45', '12:30'],
        '2027-02-06' => [],
    ]);
});
