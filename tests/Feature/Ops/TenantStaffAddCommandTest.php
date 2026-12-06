<?php

use App\Modules\Tenants\Events\StaffChanged;
use App\Modules\Tenants\Events\TenantProfileChanged;
use Illuminate\Support\Facades\Event;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * tenant:staff:add (задача 1.2.9, арх. 14.7): майстер додається під nails_app з RLS, соло стає студією,
 * calendar_version++, журнал і подія; повтор для того самого користувача — відмова.
 */

beforeEach(function () {
    $this->owner = MasterApi::member('owner', ['slug' => 'olena-nails', 'mode' => 'solo']);
    $this->tenant = $this->owner['tenant'];
});

it('adds a master with a membership, turns a solo tenant into a studio and bumps calendar_version', function () {
    Event::fake([StaffChanged::class, TenantProfileChanged::class]);
    $db = Seed::db();
    $version = (int) $db->table('tenants')->where('id', $this->tenant)->value('calendar_version');

    $this->artisan('tenant:staff:add', ['tenant' => 'olena-nails', '--phone' => '050 123 45 67', '--name' => ' Марія '])
        ->expectsOutputToContain('Майстра «Марія» додано.')
        ->expectsOutputToContain('тепер це студія')
        ->assertSuccessful();

    $user = $db->table('users')->where('phone_e164', '+380501234567')->sole();
    $staff = $db->table('staff')->where('user_id', $user->id)->sole();
    $membership = $db->table('tenant_memberships')->where('user_id', $user->id)->sole();

    expect($staff)->toMatchObject(['tenant_id' => $this->tenant, 'display_name' => 'Марія', 'position' => 1, 'is_active' => true, 'is_bookable' => true])
        ->and($membership)->toMatchObject(['tenant_id' => $this->tenant, 'staff_id' => $staff->id, 'role' => 'master', 'status' => 'active'])
        ->and($db->table('tenants')->where('id', $this->tenant)->first())->toMatchObject(['mode' => 'studio', 'calendar_version' => $version + 1, 'version' => 2])
        ->and($db->table('action_log')->where('tenant_id', $this->tenant)->orderBy('id')->pluck('operation')->all())->toBe(['tenant.profile_update', 'staff.create'])
        ->and($db->table('ops_audit_log')->where('command', 'tenant:staff:add')->value('args'))->not->toContain('1234567');
    Event::assertDispatched(StaffChanged::class, fn (StaffChanged $e) => $e->staffIds === [$staff->id] && $e->slug === 'olena-nails');
    Event::assertDispatched(TenantProfileChanged::class, fn (TenantProfileChanged $e) => $e->changed === ['mode']);

    // Новий майстер одразу входить і бачить лише себе.
    $this->withToken(MasterApi::token($user->id, $this->tenant))->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.role', 'master')
        ->assertJsonPath('data.tenant.mode', 'studio')
        ->assertJsonPath('data.staff.*.id', [$staff->id]);
});

it('reuses an existing user, accepts the tenant id and refuses a second membership', function () {
    $userId = Seed::user('+380501234567');

    $this->artisan('tenant:staff:add', ['tenant' => $this->tenant, '--phone' => '+380501234567', '--name' => 'Марія', '--role' => 'owner'])
        ->expectsOutputToContain('наявний користувач')
        ->assertSuccessful();

    expect(Seed::db()->table('tenant_memberships')->where('user_id', $userId)->value('role'))->toBe('owner');

    $this->artisan('tenant:staff:add', ['tenant' => 'olena-nails', '--phone' => '+380501234567', '--name' => 'Марія'])
        ->expectsOutputToContain('уже учасник')
        ->assertFailed();
    $this->artisan('tenant:staff:add', ['tenant' => 'olena-nails', '--phone' => $this->owner['phone'], '--name' => 'Олена'])->assertFailed();

    expect(Seed::db()->table('staff')->where('tenant_id', $this->tenant)->count())->toBe(2);
});

it('validates the options and the tenant', function () {
    $this->artisan('tenant:staff:add', ['tenant' => 'olena-nails', '--phone' => '044 123 45 67', '--name' => '', '--role' => 'admin'])
        ->expectsOutputToContain('українським мобільним')
        ->expectsOutputToContain("Вкажіть ім'я майстра")
        ->expectsOutputToContain('master або owner')
        ->assertFailed();
    $this->artisan('tenant:staff:add', ['tenant' => 'no-such-tenant', '--phone' => '0501234567', '--name' => 'Марія'])
        ->expectsOutputToContain('не знайдено')
        ->assertFailed();

    expect(Seed::db()->table('staff')->count())->toBe(1);
});
