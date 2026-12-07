<?php

use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\MeteredCall;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\SmsNotAllowed;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * CostMeter (арх. 8.9, задача 1.5.1): перевірка лімітів перед платним викликом під FOR UPDATE балансу, факт у
 * usage_events і незмінному журналі кредитів, денні витрати, корекція оцінки й повернення, перехід періоду. Виклики
 * штучні: справжні запити OpenRouter з'являться в 1.5.2.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    $this->tenant = MasterApi::member('owner')['tenant'];
    $this->meter = app(CostMeter::class);
});

afterEach(fn () => CarbonImmutable::setTestNow());

function llmCharge(int $micros, UsagePurpose $purpose = UsagePurpose::MasterAgent): UsageCharge
{
    return new UsageCharge(UsageKind::Llm, $purpose, $micros);
}

it('records a fact into usage_events, the ledger, the balance and the daily usage', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10');

    $this->meter->check($this->tenant, llmCharge(50_000));
    $recorded = Credits::use($this->tenant, 3_700, externalId: 'gen-abc');

    $event = DB::connection('pgsql_migrator')->table('usage_events')->where('id', $recorded->usageEventId)->first();

    expect($recorded->credits)->toBe(3_700)
        ->and($recorded->duplicate)->toBeFalse()
        ->and($event->external_id)->toBe('gen-abc')
        ->and((int) $event->cost_micros)->toBe(3_700)
        ->and($event->cost_status)->toBe('final')
        ->and(Credits::ledger($this->tenant))->toBe([['grant', 10_000_000, '2026-12-01'], ['usage', -3_700, '2026-12-01']])
        ->and(Credits::balance($this->tenant))->toMatchArray(['period' => '2026-12-01', 'granted' => 10_000_000, 'spent' => 3_700])
        ->and(Credits::daily($this->tenant, '2026-12-15'))->toMatchArray(['ai' => 3_700, 'client_agent' => 0, 'sms' => 0]);
});

it('charges credits with the markup of the allowance, rounded up', function () {
    Credits::allowance($this->tenant, markup: '1.5');

    expect(Credits::use($this->tenant, 1_001)->credits)->toBe(1_502)
        ->and((int) DB::connection('pgsql_migrator')->table('usage_events')->value('cost_micros'))->toBe(1_001);
});

it('does not charge twice for the same external id', function () {
    Credits::allowance($this->tenant);

    $first = Credits::use($this->tenant, 2_000, externalId: 'gen-repeat');
    $again = Credits::use($this->tenant, 9_999, externalId: 'gen-repeat');
    // Той самий id в іншого провайдера — інший факт.
    $other = Credits::use($this->tenant, 500, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder, externalId: 'gen-repeat', provider: 'turbosms');

    expect($again->duplicate)->toBeTrue()
        ->and($again->credits)->toBe(0)
        ->and($again->usageEventId)->toBe($first->usageEventId)
        ->and($other->duplicate)->toBeFalse()
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->count())->toBe(2)
        ->and(Credits::balance($this->tenant)['spent'])->toBe(2_500)
        ->and(array_column(Credits::ledger($this->tenant), 0))->toBe(['grant', 'usage', 'usage']);
});

it('refuses a call whose estimate does not fit into the remaining credits', function () {
    Credits::allowance($this->tenant, monthlyUsd: '0.01');
    Credits::use($this->tenant, 9_000);

    $this->meter->check($this->tenant, llmCharge(1_000));

    expect(fn () => $this->meter->check($this->tenant, llmCharge(1_001)))->toThrow(InsufficientCredits::class)
        ->and(Credits::balance($this->tenant)['spent'])->toBe(9_000);
});

it('checks, calls and records through meter(), and does not call when refused', function () {
    Credits::allowance($this->tenant, monthlyUsd: '0.01');
    $calls = 0;
    $call = function () use (&$calls): MeteredCall {
        $calls++;

        return new MeteredCall('відповідь', [
            new UsageRecord($this->tenant, UsageKind::Llm, UsagePurpose::MasterAgent, 'openrouter', "gen-step-{$calls}-1", costMicros: 3_000),
            new UsageRecord($this->tenant, UsageKind::Llm, UsagePurpose::MasterAgent, 'openrouter', "gen-step-{$calls}-2", costMicros: 2_000),
        ]);
    };

    expect($this->meter->meter($this->tenant, llmCharge(5_000), $call))->toBe('відповідь')
        ->and(Credits::balance($this->tenant)['spent'])->toBe(5_000)
        ->and(fn () => $this->meter->meter($this->tenant, llmCharge(5_001), $call))->toThrow(InsufficientCredits::class)
        ->and($calls)->toBe(1);
});

it('makes the paid call outside of any transaction and only for its own tenant', function () {
    Credits::allowance($this->tenant);
    $other = MasterApi::member('owner')['tenant'];
    $foreign = fn (): MeteredCall => new MeteredCall(null, [new UsageRecord($other, UsageKind::Llm, UsagePurpose::MasterAgent, 'openrouter', 'gen-x', costMicros: 1)]);

    expect(fn () => DB::connection('pgsql')->transaction(fn () => $this->meter->meter($this->tenant, llmCharge(1), fn (): MeteredCall => new MeteredCall(null, []))))
        ->toThrow(LogicException::class, 'outside of a database transaction')
        ->and(fn () => $this->meter->meter($this->tenant, llmCharge(1), $foreign))->toThrow(LogicException::class, 'another tenant')
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->count())->toBe(0);
});

it('turns an estimate into the final cost once, with an adjustment', function () {
    Credits::allowance($this->tenant);
    Credits::use($this->tenant, 5_000, externalId: 'gen-est', status: CostStatus::Estimated);

    expect($this->meter->finalize($this->tenant, 'openrouter', 'gen-est', 3_200))->toBe(-1_800)
        ->and($this->meter->finalize($this->tenant, 'openrouter', 'gen-est', 1))->toBeNull()
        ->and($this->meter->finalize($this->tenant, 'openrouter', 'gen-unknown', 1))->toBeNull()
        ->and(Credits::ledger($this->tenant))->toBe([['grant', 10_000_000, '2026-12-01'], ['usage', -5_000, '2026-12-01'], ['adjustment', 1_800, '2026-12-01']])
        ->and(Credits::balance($this->tenant)['spent'])->toBe(3_200)
        ->and(Credits::daily($this->tenant, '2026-12-15')['ai'])->toBe(3_200)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->value('cost_status'))->toBe('final');
});

it('refunds a fact once, together with its adjustment', function () {
    Credits::allowance($this->tenant);
    Credits::rate('2026-12-15', '41.25');
    $this->meter->record(new UsageRecord($this->tenant, UsageKind::Sms, UsagePurpose::Reminder, 'turbosms', 'sms-1', costNative: '0.825', currency: 'UAH', costStatus: CostStatus::Estimated, smsSegments: 1));
    $this->meter->finalize($this->tenant, 'turbosms', 'sms-1', 30_000);

    expect($this->meter->refund($this->tenant, 'turbosms', 'sms-1', 'Rejected'))->toBe(30_000)
        ->and($this->meter->refund($this->tenant, 'turbosms', 'sms-1', 'Rejected'))->toBeNull()
        ->and(Credits::balance($this->tenant)['spent'])->toBe(0)
        ->and(Credits::daily($this->tenant, '2026-12-15')['sms'])->toBe(0)
        ->and(array_column(Credits::ledger($this->tenant), 0))->toBe(['grant', 'usage', 'adjustment', 'refund'])
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->value('status'))->toBe('refunded');
});

it('converts hryvnias to dollars at the NBU rate of the day or the last known one', function () {
    Credits::allowance($this->tenant);
    Credits::rate('2026-12-12', '41.25');
    Credits::rate('2026-12-16', '50');

    // 0.825 ₴ / 41.25 = $0.02 (курс 12.12 — останній до 15.12; курс 16.12 ще не діє).
    $recorded = $this->meter->record(new UsageRecord($this->tenant, UsageKind::Sms, UsagePurpose::Reminder, 'turbosms', 'sms-2', costNative: '0.825', currency: 'UAH', smsSegments: 1));

    expect($recorded->credits)->toBe(20_000)
        ->and(Credits::daily($this->tenant, '2026-12-15')['sms'])->toBe(20_000)
        ->and(Credits::daily($this->tenant, '2026-12-15')['ai'])->toBe(0);
});

it('records nothing when the cost in another currency has no rate', function () {
    Credits::allowance($this->tenant);

    expect(fn () => $this->meter->record(new UsageRecord($this->tenant, UsageKind::Sms, UsagePurpose::Reminder, 'turbosms', 'sms-3', costNative: '1', currency: 'UAH')))
        ->toThrow(UsageCostUnknown::class)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->count())->toBe(0);
});

it('enforces the daily AI limit and the client agent share of it, but not for SMS', function () {
    Credits::allowance($this->tenant, dailyAiUsd: '0.01', share: '0.6');
    Credits::use($this->tenant, 3_000);
    Credits::use($this->tenant, 5_000, purpose: UsagePurpose::ClientAgent);

    // AI за день: 8 000 з 10 000; клієнтський агент: 5 000 з 6 000.
    $this->meter->check($this->tenant, llmCharge(1_000, UsagePurpose::ClientAgent));
    $this->meter->check($this->tenant, llmCharge(2_000));
    $this->meter->check($this->tenant, new UsageCharge(UsageKind::Sms, UsagePurpose::Reminder, 50_000));

    expect(fn () => $this->meter->check($this->tenant, llmCharge(1_001, UsagePurpose::ClientAgent)))
        ->toThrow(fn (DailyAiLimitExceeded $e) => expect($e->clientAgentShare)->toBeTrue())
        ->and(fn () => $this->meter->check($this->tenant, llmCharge(2_001)))
        ->toThrow(fn (DailyAiLimitExceeded $e) => expect($e->clientAgentShare)->toBeFalse())
        ->and(fn () => $this->meter->check($this->tenant, new UsageCharge(UsageKind::Stt, UsagePurpose::Stt, 2_001)))
        ->toThrow(DailyAiLimitExceeded::class);

    // Нова доба за Києвом — ліміт скинуто.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 00:00:01', 'Europe/Kyiv'));
    $this->meter->check($this->tenant, llmCharge(10_000));
});

it('refuses SMS when the allowance disables them', function () {
    Credits::allowance($this->tenant, sms: false);

    expect(fn () => $this->meter->check($this->tenant, new UsageCharge(UsageKind::Sms, UsagePurpose::Reminder, 1)))->toThrow(SmsNotAllowed::class);
    $this->meter->check($this->tenant, llmCharge(1));
});

it('refuses every paid call of a tenant without an allowance', function () {
    expect(fn () => $this->meter->check($this->tenant, llmCharge(0)))->toThrow(InsufficientCredits::class)
        ->and(Credits::balance($this->tenant))->toMatchArray(['period' => '2026-12-01', 'granted' => 0, 'spent' => 0]);
});

it('rolls the period over lazily on the first call of a month', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-20 10:00', 'Europe/Kyiv'));
    Credits::allowance($this->tenant, monthlyUsd: '1');
    Credits::use($this->tenant, 300_000);

    // 1 грудня 00:01 за Києвом — ще 30 листопада за UTC.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 00:01', 'Europe/Kyiv'));
    $this->meter->check($this->tenant, llmCharge(1_000));

    expect(Credits::ledger($this->tenant))->toBe([
        ['grant', 1_000_000, '2026-11-01'],
        ['usage', -300_000, '2026-11-01'],
        ['expiry', -700_000, '2026-11-01'],
        ['grant', 1_000_000, '2026-12-01'],
    ])->and(Credits::balance($this->tenant))->toMatchArray(['period' => '2026-12-01', 'granted' => 1_000_000, 'spent' => 0]);
});

it('gives the run budgets of the allowance, or the defaults without one', function () {
    expect($this->meter->runBudget($this->tenant, RunBudget::MasterTurn))->toBe(50_000)
        ->and($this->meter->runBudget($this->tenant, RunBudget::ClientTurn))->toBe(20_000);

    Credits::allowance($this->tenant, budgets: ['master_turn' => '0.08']);

    expect($this->meter->runBudget($this->tenant, RunBudget::MasterTurn))->toBe(80_000)
        ->and($this->meter->runBudget($this->tenant, RunBudget::GuardS2))->toBe(30_000);
});

it('keeps the balance equal to the sums of the append-only ledger', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1');
    Credits::use($this->tenant, 12_345);
    Credits::use($this->tenant, 678, kind: UsageKind::Stt, purpose: UsagePurpose::Stt, status: CostStatus::Estimated, externalId: 'gen-stt');
    $this->meter->finalize($this->tenant, 'openrouter', 'gen-stt', 900);

    $sums = DB::connection('pgsql_migrator')->selectOne(<<<'SQL'
        select sum(credits) filter (where entry_type = 'grant') as granted,
               -sum(credits) filter (where entry_type in ('usage', 'adjustment', 'refund')) as spent
          from credit_ledger where tenant_id = ?
        SQL, [$this->tenant]);

    expect(Credits::balance($this->tenant))->toMatchArray(['granted' => (int) $sums->granted, 'spent' => (int) $sums->spent])
        ->and((int) $sums->spent)->toBe(13_245);
});
