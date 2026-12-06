<?php

use App\Modules\Billing\Actions\GrantCredits;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\TestCase;

/*
 * GET /api/v1/usage (арх. 7.4, 8.9, задача 1.5.1): майстер бачить лише відсоток залишку кредитів AI і SMS, стан, кінець
 * періоду й чи вичерпано денний ліміт AI — без сум.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Марія');
    $this->tenant = $this->owner['tenant'];
});

afterEach(fn () => CarbonImmutable::setTestNow());

function usage(TestCase $test, string $token): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token)->getJson('/api/v1/usage');
}

it('shows the remaining credits in percent to every member of the studio, without sums', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10');
    Credits::use($this->tenant, 2_000_000);
    Credits::use($this->tenant, 800_000, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder);

    $owner = usage($this, MasterApi::token($this->owner['user'], $this->tenant))->assertOk();
    $master = usage($this, MasterApi::token($this->master['user'], $this->tenant))->assertOk();

    expect($owner->json('data'))->toBe([
        'remaining_percent' => 72,
        'state' => 'ok',
        'period_ends_on' => '2026-12-31',
        'ai_daily_limit_reached' => false,
    ])->and($master->json('data'))->toBe($owner->json('data'))
        ->and((string) $owner->getContent())->not->toContain('2000000')->not->toContain('10000000');
});

it('reports the state at 20, 5 and 0 percent and keeps 0 for no credits at all', function (int $spent, int $percent, string $state) {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');

    if ($spent > 0) {
        Credits::use($this->tenant, $spent);
    }

    expect(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->assertOk()->json('data'))
        ->toMatchArray(['remaining_percent' => $percent, 'state' => $state]);
})->with([
    'full' => [0, 100, 'ok'],
    '21 %' => [790_000, 21, 'ok'],
    '20 %' => [800_000, 20, 'low'],
    '5 %' => [950_000, 5, 'critical'],
    'a crumb' => [999_999, 1, 'critical'],
    'none' => [1_000_000, 0, 'exhausted'],
    'overspent' => [1_200_000, 0, 'exhausted'],
]);

it('reports the daily AI limit', function () {
    Credits::allowance($this->tenant, dailyAiUsd: '0.01');
    Credits::use($this->tenant, 10_000, kind: UsageKind::Stt, purpose: UsagePurpose::Stt);

    expect(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->json('data.ai_daily_limit_reached'))->toBeTrue();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 00:00:01', 'Europe/Kyiv'));
    expect(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->json('data.ai_daily_limit_reached'))->toBeFalse();
});

it('shows the real percent after a call refused for an estimate bigger than the credits left above 5 percent', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10', dailyAiUsd: '3');
    Credits::use($this->tenant, 7_900_000, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder);

    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Sms, UsagePurpose::Reminder, 2_500_000)))
        ->toThrow(InsufficientCredits::class)
        ->and(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->json('data'))
        ->toMatchArray(['remaining_percent' => 21, 'state' => 'ok', 'ai_daily_limit_reached' => false]);
});

it('shows the credits as exhausted after a call refused with a crumb left, as the notification said, until they grow', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');
    Credits::use($this->tenant, 970_000);
    $token = MasterApi::token($this->owner['user'], $this->tenant);

    expect(usage($this, $token)->json('data'))->toMatchArray(['remaining_percent' => 3, 'state' => 'critical']);

    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 50_000)))
        ->toThrow(InsufficientCredits::class);
    Credits::use($this->tenant, 1_000, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder);

    expect(usage($this, $token)->json('data'))->toMatchArray(['remaining_percent' => 0, 'state' => 'exhausted'])
        ->and(DB::connection('pgsql_migrator')->table('staff_notifications')->where('tenant_id', $this->tenant)->pluck('title')->all())
        ->toContain('Кредити AI і SMS вичерпано');

    app(TenantDb::class)->run($this->tenant, fn (Connection $db) => app(GrantCredits::class)
        ->handle($db, $this->tenant, 1_000_000, 'test', 'test', CarbonImmutable::now()));

    expect(usage($this, $token)->json('data'))->toMatchArray(['remaining_percent' => 51, 'state' => 'ok']);
});

it('reports the daily AI limit after a call refused with a crumb of it left, but not for a too big estimate', function () {
    // Сценарій приймання 1.5.1: денний ліміт $3, витрачено $2.90, виклик з оцінкою $0.20.
    Credits::allowance($this->tenant, monthlyUsd: '10', dailyAiUsd: '3');
    Credits::use($this->tenant, 2_000_000);
    $token = MasterApi::token($this->owner['user'], $this->tenant);
    $meter = app(CostMeter::class);

    // 1/3 ліміту лишилося: виклик на $1.50 не влазить, але ліміт не вичерпано.
    expect(fn () => $meter->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 1_500_000)))
        ->toThrow(DailyAiLimitExceeded::class)
        ->and(usage($this, $token)->json('data.ai_daily_limit_reached'))->toBeFalse();

    Credits::use($this->tenant, 900_000);
    expect(fn () => $meter->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 200_000)))
        ->toThrow(DailyAiLimitExceeded::class)
        ->and(usage($this, $token)->json('data.ai_daily_limit_reached'))->toBeTrue()
        ->and(DB::connection('pgsql_migrator')->table('staff_notifications')->where('tenant_id', $this->tenant)->pluck('title')->all())
        ->toBe(['Денний ліміт AI вичерпано']);
});

it('shows a new month as full before the rollover reaches the tenant', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1');
    Credits::use($this->tenant, 900_000);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 00:01', 'Europe/Kyiv'));

    expect(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->json('data'))
        ->toMatchArray(['remaining_percent' => 100, 'state' => 'ok', 'period_ends_on' => '2027-01-31'])
        // GET нічого не змінює: перехід робить credits:rollover або перший платний виклик.
        ->and(Credits::balance($this->tenant)['period'])->toBe('2026-12-01');
});

it('shows no credits to a tenant without an allowance', function () {
    expect(usage($this, MasterApi::token($this->owner['user'], $this->tenant))->assertOk()->json('data'))->toBe([
        'remaining_percent' => 0,
        'state' => 'exhausted',
        'period_ends_on' => '2026-12-31',
        'ai_daily_limit_reached' => true,
    ]);
});

it('requires a staff token', function () {
    $this->getJson('/api/v1/usage')->assertUnauthorized();
});
