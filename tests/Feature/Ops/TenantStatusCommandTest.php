<?php

use App\Modules\Identity\Support\LoginCodes;
use App\Platform\EdgeCache\PurgeEdgeCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * tenant:suspend і tenant:resume (задача 1.2.9; арх. 5.3, 5.5, 7.3, 14.7): призупинений тенант не знаходиться за slug,
 * вхід і API майстра відповідають 403 tenant_suspended, сторінки чистяться на edge; відновлення повертає доступ.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    Queue::fake([PurgeEdgeCache::class]);
    $this->fixture = PublicApi::tenant();
    $this->owner = MasterApi::member('owner', tenantId: $this->fixture['tenant']);
    $this->token = MasterApi::token($this->owner['user'], $this->fixture['tenant']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

function suspendedLogin(object $test, string $phone, ?string $tenantId = null): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->postJson('/api/v1/auth/token', array_filter([
        'phone' => $phone, 'code' => app(LoginCodes::class)->issue($phone), 'device_id' => 'd-1', 'device_name' => 'Pixel', 'tenant_id' => $tenantId,
    ]));
}

function suspendedMe(object $test, string $token): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token)->getJson('/api/v1/me');
}

it('suspends a tenant: no public pages, no login and no master API, the data stays', function () {
    $this->artisan('tenant:suspend', ['tenant' => $this->fixture['slug']])->expectsOutputToContain('призупинено')->assertSuccessful();

    expect(Seed::db()->table('tenants')->where('id', $this->fixture['tenant'])->value('status'))->toBe('suspended')
        ->and(Seed::db()->table('action_log')->where('entity_id', $this->fixture['tenant'])->value('operation'))->toBe('tenant.suspend');
    Queue::assertPushed(PurgeEdgeCache::class, fn (PurgeEdgeCache $job) => in_array("https://example.ua/{$this->fixture['slug']}/book", $job->urls, true));

    suspendedMe($this, $this->token)->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
    suspendedLogin($this, $this->owner['phone'])->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
    suspendedLogin($this, $this->owner['phone'], $this->fixture['tenant'])->assertForbidden()->assertJsonPath('code', 'tenant_suspended');
    $this->getJson("/api/public/v1/{$this->fixture['slug']}/consent")->assertNotFound();

    $this->artisan('tenant:suspend', ['tenant' => $this->fixture['tenant']])->expectsOutputToContain('уже призупинено')->assertSuccessful();

    $this->artisan('tenant:resume', ['tenant' => $this->fixture['slug']])->expectsOutputToContain('відновлено')->assertSuccessful();

    suspendedMe($this, $this->token)->assertOk();
    suspendedLogin($this, $this->owner['phone'])->assertCreated();
    $this->getJson("/api/public/v1/{$this->fixture['slug']}/consent")->assertOk();
    expect(Seed::db()->table('ops_audit_log')->orderBy('id')->pluck('command')->all())->toBe(['tenant:suspend', 'tenant:suspend', 'tenant:resume']);
});

it('logs in to another tenant of the user when one of them is suspended', function () {
    $other = MasterApi::member('master', tenantId: Seed::tenant());
    Seed::db()->table('tenant_memberships')->where('id', $other['membership'])->update(['user_id' => $this->owner['user']]);
    Seed::db()->table('staff')->where('id', $other['staff'])->update(['user_id' => $this->owner['user']]);

    $this->artisan('tenant:suspend', ['tenant' => $this->fixture['tenant']])->assertSuccessful();

    suspendedLogin($this, $this->owner['phone'])->assertCreated()->assertJsonPath('data.tenant_id', $other['tenant']);
});

it('reports an unknown tenant', function () {
    $this->artisan('tenant:suspend', ['tenant' => 'no-such-tenant'])->expectsOutputToContain('не знайдено')->assertFailed();
    $this->artisan('tenant:resume', ['tenant' => (string) Str::uuid7()])->assertFailed();
});
