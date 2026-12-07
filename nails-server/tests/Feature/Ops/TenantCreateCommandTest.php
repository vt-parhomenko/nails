<?php

use App\Modules\Scheduling\Actions\CreateDefaultBookingRules;
use Carbon\CarbonImmutable;
use Tests\Support\Schema\Seed;

/*
 * tenant:create (задача 1.1.4, арх. 14.7): усе потрібне для запису створюється атомарно під nails_ops,
 * а кожен виклик — і вдалий, і невдалий — потрапляє в ops_audit_log.
 */

/**
 * @return array<string, mixed>
 */
function tenantCreateOptions(array $overrides = []): array
{
    return array_merge([
        '--name' => 'Олена Манікюр',
        '--slug' => 'olena-nails',
        '--owner-phone' => '+380671234567',
    ], $overrides);
}

/**
 * @return list<object>
 */
function opsAudit(): array
{
    return Seed::db()->table('ops_audit_log')->orderBy('id')->get()->all();
}

it('creates a bookable tenant with its owner, staff, membership, default rules and a weekly template', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00:00', 'UTC'));

    $this->artisan('tenant:create', tenantCreateOptions(['--owner-name' => 'Олена']))
        ->expectsOutputToContain('Тенант «Олена Манікюр» створено.')
        ->expectsOutputToContain('ops auth:login-code +380671234567')
        ->assertSuccessful();

    $db = Seed::db();
    $tenant = $db->table('tenants')->where('slug', 'olena-nails')->first();
    $user = $db->table('users')->where('phone_e164', '+380671234567')->first();
    $staff = $db->table('staff')->where('tenant_id', $tenant->id)->get();
    $membership = $db->table('tenant_memberships')->where('tenant_id', $tenant->id)->first();
    $rules = $db->table('booking_rules')->where('tenant_id', $tenant->id)->get();
    $template = $db->table('schedule_templates')->where('tenant_id', $tenant->id)->first();
    $intervals = $db->table('schedule_template_intervals')->where('template_id', $template->id)->orderBy('weekday')->get();

    expect([$tenant->name, $tenant->mode, $tenant->timezone, $tenant->status, $tenant->show_in_catalog, $tenant->contacts])
        ->toBe(['Олена Манікюр', 'solo', 'Europe/Kyiv', 'active', false, '{}'])
        ->and($user->name)->toBe('Олена')
        ->and($staff)->toHaveCount(1)
        ->and([$staff[0]->user_id, $staff[0]->display_name, $staff[0]->is_bookable, $staff[0]->is_active])
        ->toBe([$user->id, 'Олена', true, true])
        ->and([$membership->user_id, $membership->staff_id, $membership->role, $membership->status])
        ->toBe([$user->id, $staff[0]->id, 'owner', 'active'])
        ->and($rules)->toHaveCount(1)
        ->and((array) $rules[0])->toMatchArray([
            'date_from' => null,
            'date_to' => null,
            'min_lead_minutes' => CreateDefaultBookingRules::MIN_LEAD_MINUTES,
            'horizon_days' => CreateDefaultBookingRules::HORIZON_DAYS,
            'slot_step_minutes' => null,
            'default_buffer_before_min' => 0,
            'default_buffer_after_min' => 0,
            'compaction_enabled' => true,
            'compaction_slots' => 3,
            'confirmation_mode' => 'auto',
            'reminders_enabled' => true,
            'reminder_time' => '18:00:00',
            'allow_any_staff' => false,
        ])
        ->and([$template->staff_id, $template->valid_from, $template->valid_to])->toBe([$staff[0]->id, '2026-12-07', null])
        ->and($intervals->map(fn (object $i) => [$i->weekday, $i->start_time, $i->end_time, $i->kind])->all())->toBe([
            [1, '09:00:00', '18:00:00', 'work'],
            [2, '09:00:00', '18:00:00', 'work'],
            [3, '09:00:00', '18:00:00', 'work'],
            [4, '09:00:00', '18:00:00', 'work'],
            [5, '09:00:00', '18:00:00', 'work'],
        ]);
});

it('starts the weekly template on the current date of the tenant time zone', function () {
    // 23:30 UTC 7 грудня — це вже 8 грудня в Києві.
    $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30:00', 'UTC'));

    $this->artisan('tenant:create', tenantCreateOptions())->assertSuccessful();

    expect(Seed::db()->table('schedule_templates')->value('valid_from'))->toBe('2026-12-08');
});

it('normalizes the owner phone and uses the tenant name for the owner staff record by default', function () {
    $this->artisan('tenant:create', tenantCreateOptions(['--owner-phone' => '067 123 45 67', '--mode' => 'studio']))
        ->assertSuccessful();

    $db = Seed::db();

    expect($db->table('users')->pluck('phone_e164')->all())->toBe(['+380671234567'])
        ->and($db->table('users')->value('name'))->toBeNull()
        ->and($db->table('staff')->value('display_name'))->toBe('Олена Манікюр')
        ->and($db->table('tenants')->value('mode'))->toBe('studio');
});

it('reuses the existing user when the owner already works in another tenant', function () {
    $this->artisan('tenant:create', tenantCreateOptions())->assertSuccessful();
    $this->artisan('tenant:create', tenantCreateOptions(['--slug' => 'olena-studio', '--name' => 'Студія Олени']))
        ->expectsOutputToContain('наявний користувач')
        ->assertSuccessful();

    $db = Seed::db();

    expect($db->table('users')->count())->toBe(1)
        ->and($db->table('tenant_memberships')->where('user_id', $db->table('users')->value('id'))->count())->toBe(2)
        ->and($db->table('tenants')->count())->toBe(2);
});

it('rejects invalid input without creating anything', function (array $overrides, string $message) {
    $this->artisan('tenant:create', tenantCreateOptions($overrides))
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Seed::db()->table('tenants')->count())->toBe(0)
        ->and(Seed::db()->table('users')->count())->toBe(0);
})->with([
    'invalid slug' => [['--slug' => 'Olena_Nails'], 'Неприпустимий slug «Olena_Nails»'],
    'reserved slug' => [['--slug' => 'admin'], 'Неприпустимий slug «admin»'],
    'empty name' => [['--name' => '  '], 'Вкажіть назву тенанта'],
    'landline phone' => [['--owner-phone' => '+380442345678'], 'українським мобільним номером'],
    'foreign phone' => [['--owner-phone' => '+48601234567'], 'українським мобільним номером'],
    'missing phone' => [['--owner-phone' => null], 'українським мобільним номером'],
    'unknown mode' => [['--mode' => 'salon'], 'solo або studio'],
    'unknown time zone' => [['--timezone' => 'Europe/Kiev2'], 'Невідомий часовий пояс'],
]);

it('refuses a taken slug and keeps the existing tenant intact', function () {
    $this->artisan('tenant:create', tenantCreateOptions())->assertSuccessful();

    $this->artisan('tenant:create', tenantCreateOptions(['--owner-phone' => '+380501112233']))
        ->expectsOutputToContain('Тенант зі slug «olena-nails» уже існує.')
        ->assertFailed();

    expect(Seed::db()->table('tenants')->count())->toBe(1)
        ->and(Seed::db()->table('users')->count())->toBe(1);
});

it('refuses an old slug of another tenant: it redirects to that tenant (task 1.3.1)', function () {
    $other = Seed::tenant(['slug' => 'olena-studio']);
    Seed::db()->table('tenant_slug_history')->insert(['tenant_id' => $other, 'slug' => 'olena-nails']);

    $this->artisan('tenant:create', tenantCreateOptions())
        ->expectsOutputToContain('Тенант зі slug «olena-nails» уже існує.')
        ->assertFailed();

    expect(Seed::db()->table('tenants')->count())->toBe(1);
});

it('writes every call to ops_audit_log with the owner phone masked', function () {
    $this->artisan('tenant:create', tenantCreateOptions())->assertSuccessful();
    $this->artisan('tenant:create', tenantCreateOptions())->assertFailed();

    $entries = opsAudit();

    expect($entries)->toHaveCount(2)
        ->and(array_map(fn (object $e) => [$e->command, $e->operator, $e->exit_code], $entries))->toBe([
            ['tenant:create', 'test-operator', 0],
            ['tenant:create', 'test-operator', 1],
        ])
        ->and($entries[0]->finished_at)->not->toBeNull()
        ->and(json_decode($entries[0]->args, true))->toEqual([
            '--name' => 'Олена Манікюр',
            '--slug' => 'olena-nails',
            '--owner-phone' => '+380*****4567',
            '--owner-name' => null,
            '--mode' => 'solo',
            '--timezone' => 'Europe/Kyiv',
        ])
        ->and($entries[0]->args)->not->toContain('671234567');
});
