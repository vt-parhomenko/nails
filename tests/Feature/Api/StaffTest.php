<?php

use App\Modules\Identity\Support\LoginCodes;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Персонал у API майстра (задача 1.2.9; арх. 4.2, 5.6, 6.8, 7.4): список, зміна майстра власником з If-Match,
 * calendar_version++ для змін, що впливають на вікна, purge сторінок; вимкнений майстер не входить у застосунок.
 */

beforeEach(function () {
    Queue::fake([PurgeEdgeCache::class]);
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'studio-staff']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['position' => 1]);
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function staffApi(object $test, string $method, string $uri, array $body = [], ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->ownerToken)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

function staffCalendarVersion(string $tenantId): int
{
    return (int) Seed::db()->table('tenants')->where('id', $tenantId)->value('calendar_version');
}

it('lists every master to the owner and only themselves to a master', function () {
    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['is_active' => false]);

    staffApi($this, 'GET', 'staff')->assertOk()->assertExactJson(['data' => [
        ['id' => $this->owner['staff'], 'display_name' => 'Олена', 'bio' => null, 'color' => null, 'position' => 0,
            'is_bookable' => true, 'is_active' => true, 'has_account' => true, 'version' => 1],
        ['id' => $this->master['staff'], 'display_name' => 'Марія', 'bio' => null, 'color' => null, 'position' => 1,
            'is_bookable' => true, 'is_active' => false, 'has_account' => true, 'version' => 1],
    ]]);

    Seed::db()->table('staff')->where('id', $this->master['staff'])->update(['is_active' => true]);
    staffApi($this, 'GET', 'staff', token: $this->masterToken)->assertOk()->assertJsonPath('data.*.id', [$this->master['staff']]);
});

it('changes a master with If-Match and bumps calendar_version only for what affects the windows', function () {
    $version = staffCalendarVersion($this->tenant);
    $uri = "staff/{$this->master['staff']}";

    staffApi($this, 'PATCH', $uri, ['display_name' => 'x'])->assertStatus(428);
    staffApi($this, 'PATCH', $uri, ['display_name' => 'x'], headers: ['If-Match' => '5'])->assertStatus(412);

    staffApi($this, 'PATCH', $uri, ['display_name' => ' Марія  Коваль ', 'bio' => 'Манікюр і педикюр', 'color' => '#E91E63'], headers: ['If-Match' => '1'])
        ->assertOk()
        ->assertJsonPath('data.display_name', 'Марія Коваль')
        ->assertJsonPath('data.color', '#e91e63')
        ->assertJsonPath('data.version', 2);
    expect(staffCalendarVersion($this->tenant))->toBe($version);

    staffApi($this, 'PATCH', $uri, ['is_bookable' => false], headers: ['If-Match' => '2'])->assertOk()->assertJsonPath('data.is_bookable', false);
    expect(staffCalendarVersion($this->tenant))->toBe($version + 1);

    staffApi($this, 'PATCH', $uri, ['is_bookable' => false], headers: ['If-Match' => '3'])->assertOk()->assertJsonPath('data.version', 3);
    expect(staffCalendarVersion($this->tenant))->toBe($version + 1);

    $log = Seed::db()->table('action_log')->where('entity_id', $this->master['staff'])->orderBy('id')->get();
    expect($log->pluck('operation')->all())->toBe(['staff.update', 'staff.update'])
        ->and(json_decode((string) $log[1]->before, true))->toBe(['is_bookable' => true])
        ->and(json_decode((string) $log[1]->after, true))->toBe(['is_bookable' => false]);
    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => in_array('https://example.ua/studio-staff/book', $job->urls, true));
});

it('lets only the owner change masters and refuses to switch off oneself or the last active master', function () {
    staffApi($this, 'PATCH', "staff/{$this->master['staff']}", ['display_name' => 'Я'], $this->masterToken, ['If-Match' => '1'])->assertForbidden();

    staffApi($this, 'PATCH', "staff/{$this->owner['staff']}", ['is_active' => false], headers: ['If-Match' => '1'])
        ->assertUnprocessable()->assertJsonPath('errors.is_active.0', __('tenants.staff_deactivate_self'));

    staffApi($this, 'PATCH', 'staff/'.Seed::staff(Seed::tenant()), ['display_name' => 'Чужа'], headers: ['If-Match' => '1'])->assertNotFound();
    staffApi($this, 'PATCH', "staff/{$this->master['staff']}", ['color' => 'red', 'position' => -1], headers: ['If-Match' => '1'])
        ->assertUnprocessable()->assertJsonValidationErrors(['color', 'position'], 'errors');

    Seed::db()->table('staff')->where('id', $this->owner['staff'])->update(['is_active' => false]);
    $other = MasterApi::member('owner', tenantId: $this->tenant, name: 'Ще власниця');
    staffApi($this, 'PATCH', "staff/{$this->master['staff']}", ['is_active' => false], MasterApi::token($other['user'], $this->tenant), ['If-Match' => '1'])
        ->assertOk();
    staffApi($this, 'PATCH', "staff/{$other['staff']}", ['is_active' => false], MasterApi::token($other['user'], $this->tenant), ['If-Match' => '1'])
        ->assertUnprocessable();
});

it('locks a switched-off master out of the app until they are switched on again', function () {
    staffApi($this, 'GET', 'me', token: $this->masterToken)->assertOk();

    staffApi($this, 'PATCH', "staff/{$this->master['staff']}", ['is_active' => false], headers: ['If-Match' => '1'])->assertOk();

    staffApi($this, 'GET', 'me', token: $this->masterToken)->assertForbidden()->assertJsonPath('code', 'forbidden');
    $this->postJson('/api/v1/auth/token', [
        'phone' => $this->master['phone'], 'code' => app(LoginCodes::class)->issue($this->master['phone']), 'device_id' => 'd-2', 'device_name' => 'Pixel',
    ])->assertForbidden()->assertJsonPath('code', 'no_active_membership');

    staffApi($this, 'PATCH', "staff/{$this->master['staff']}", ['is_active' => true], headers: ['If-Match' => '2'])->assertOk();
    staffApi($this, 'GET', 'me', token: $this->masterToken)->assertOk();
});
