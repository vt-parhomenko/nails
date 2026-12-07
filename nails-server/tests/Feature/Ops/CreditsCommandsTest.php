<?php

use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use Carbon\CarbonImmutable;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Schema\Seed;

/*
 * Команди кредитів оператора (арх. 8.9, 14.7, задача 1.5.1): credits:set-allowance (історія лімітів), credits:grant
 * (разове поповнення), credits:report (тенант під nails_app, усі — під nails_ops); типовий ліміт у tenant:create і
 * demo:seed. Кожен виклик — у ops_audit_log.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    $this->tenant = MasterApi::member('owner', ['slug' => 'olena-nails'])['tenant'];
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @return list<object> */
function allowanceHistory(string $tenant): array
{
    return Seed::db()->table('credit_allowances')->where('tenant_id', $tenant)->orderBy('effective_from')->orderBy('id')->get()->all();
}

it('sets the first allowance and grants the current month at once', function () {
    $this->artisan('credits:set-allowance', ['tenant' => 'olena-nails', '--monthly-usd' => '20', '--daily-ai-usd' => '2.5', '--per-turn-usd' => '0.08', '--sms' => 'off', '--note' => 'Пілот'])
        ->expectsOutputToContain('обсяг поточного місяця нараховано')
        ->assertSuccessful();

    $allowance = allowanceHistory($this->tenant)[0];

    expect((int) $allowance->monthly_credits)->toBe(20_000_000)
        ->and((int) $allowance->daily_ai_cap)->toBe(2_500_000)
        ->and(json_decode((string) $allowance->run_budgets, true))->toMatchArray(['master_turn' => 80_000, 'client_turn' => 20_000])
        ->and($allowance->sms_enabled)->toBeFalse()
        ->and((string) $allowance->markup)->toBe('1.000')
        ->and($allowance->set_by)->toBe('test-operator')
        ->and($allowance->note)->toBe('Пілот')
        ->and(Credits::ledger($this->tenant))->toBe([['grant', 20_000_000, '2026-12-01']])
        ->and(Credits::balance($this->tenant))->toMatchArray(['granted' => 20_000_000, 'spent' => 0])
        ->and(Seed::db()->table('ops_audit_log')->where('command', 'credits:set-allowance')->value('exit_code'))->toBe(0);
});

it('keeps the history: changes only the given options, the monthly amount from the next month', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10', dailyAiUsd: '3');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 12:00', 'Europe/Kyiv'));

    $this->artisan('credits:set-allowance', ['tenant' => $this->tenant, '--monthly-usd' => '15', '--markup' => '1.25', '--client-share' => '0.5'])
        ->expectsOutputToContain('з наступного місяця')
        ->assertSuccessful();

    $history = allowanceHistory($this->tenant);

    expect($history)->toHaveCount(2)
        ->and((int) $history[1]->monthly_credits)->toBe(15_000_000)
        ->and((int) $history[1]->daily_ai_cap)->toBe(3_000_000)
        ->and((string) $history[1]->markup)->toBe('1.250')
        ->and((string) $history[1]->client_agent_share)->toBe('0.500')
        // Поточний місяць — без змін, новий обсяг — 1 січня.
        ->and(Credits::balance($this->tenant)['granted'])->toBe(10_000_000)
        ->and(Credits::use($this->tenant, 1_000)->credits)->toBe(1_250);
});

it('rejects invalid options without changing anything', function (array $options) {
    Credits::allowance($this->tenant);

    $this->artisan('credits:set-allowance', ['tenant' => $this->tenant, ...$options])->assertFailed();

    expect(allowanceHistory($this->tenant))->toHaveCount(1);
})->with([
    'nothing to change' => [[]],
    'negative' => [['--monthly-usd' => '-1']],
    'comma' => [['--daily-ai-usd' => '0,5']],
    'too precise' => [['--per-turn-usd' => '0.0000001']],
    'share above 1' => [['--client-share' => '1.5']],
    'markup below 1' => [['--markup' => '0.9']],
    'sms' => [['--sms' => 'yes']],
]);

it('refuses an unknown tenant', function () {
    $this->artisan('credits:set-allowance', ['tenant' => 'nobody', '--monthly-usd' => '1'])->expectsOutputToContain('не знайдено')->assertFailed();
    $this->artisan('credits:grant', ['tenant' => 'nobody', '--usd' => '1', '--reason' => 'x'])->assertFailed();
    $this->artisan('credits:report', ['--tenant' => 'nobody'])->assertFailed();
});

it('grants credits once with a reason in the ledger', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10');
    Credits::use($this->tenant, 9_500_000);

    $this->artisan('credits:grant', ['tenant' => 'olena-nails', '--usd' => '5', '--reason' => 'Пілот: додатковий обсяг'])
        ->expectsOutputToContain('Нараховано $5.00 на 2026-12')
        ->expectsOutputToContain('$5.50 / $15.00 (36%)')
        ->assertSuccessful();

    $grant = Seed::db()->table('credit_ledger')->where('tenant_id', $this->tenant)->where('entry_type', 'grant')->orderByDesc('id')->first();

    expect((int) $grant->credits)->toBe(5_000_000)
        ->and($grant->note)->toBe('Пілот: додатковий обсяг')
        ->and($grant->created_by)->toBe('test-operator')
        ->and($grant->idempotency_key)->toStartWith('grant:manual:')
        ->and(Credits::balance($this->tenant))->toMatchArray(['granted' => 15_000_000, 'spent' => 9_500_000]);
});

it('rejects a grant without an amount or a reason', function (array $options) {
    Credits::allowance($this->tenant);

    $this->artisan('credits:grant', ['tenant' => $this->tenant, ...$options])->assertFailed();

    expect(Credits::ledger($this->tenant))->toHaveCount(1);
})->with([
    'no amount' => [['--reason' => 'x']],
    'zero' => [['--usd' => '0', '--reason' => 'x']],
    'no reason' => [['--usd' => '1']],
]);

it('reports one tenant under its own context and all tenants for the operator', function () {
    $other = MasterApi::member('owner', ['slug' => 'maria-nails'])['tenant'];
    Credits::allowance($this->tenant, monthlyUsd: '10');
    Credits::allowance($other, monthlyUsd: '5');
    Credits::use($this->tenant, 1_234_567);
    Credits::use($this->tenant, 200_000, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder);
    Credits::use($other, 50_000, kind: UsageKind::Stt, purpose: UsagePurpose::Stt);

    $this->artisan('credits:report', ['--tenant' => 'olena-nails'])
        ->expectsOutputToContain('2026-12')
        ->expectsTable(
            ['slug', 'granted', 'spent', 'remaining', 'used', 'llm', 'stt', 'sms', 'other', 'calls'],
            [['olena-nails', '$10.00', '$1.43', '$8.57', '14%', '$1.234567', '$0.000000', '$0.200000', '$0.000000', 2]],
        )
        ->assertSuccessful();

    $this->artisan('credits:report')
        ->expectsTable(
            ['slug', 'granted', 'spent', 'remaining', 'used', 'llm', 'stt', 'sms', 'other', 'calls'],
            [
                ['maria-nails', '$5.00', '$0.05', '$4.95', '1%', '$0.000000', '$0.050000', '$0.000000', '$0.000000', 1],
                ['olena-nails', '$10.00', '$1.43', '$8.57', '14%', '$1.234567', '$0.000000', '$0.200000', '$0.000000', 2],
            ],
        )
        ->assertSuccessful();

    $this->artisan('credits:report', ['--month' => '2026-11'])->expectsOutputToContain('кредитів не нараховано')->assertSuccessful();
    $this->artisan('credits:report', ['--month' => '2026-13'])->assertFailed();
});

it('gives a new tenant the default allowance and adds it to an older demo tenant', function () {
    Seed::catalog();
    $this->artisan('tenant:create', ['--name' => 'Нова', '--slug' => 'nova-nails', '--owner-phone' => '+380671112299'])->assertSuccessful();
    $tenant = (string) Seed::db()->table('tenants')->where('slug', 'nova-nails')->value('id');

    expect((int) allowanceHistory($tenant)[0]->monthly_credits)->toBe(10_000_000)
        ->and((int) allowanceHistory($tenant)[0]->daily_ai_cap)->toBe(3_000_000)
        ->and(allowanceHistory($tenant)[0]->set_by)->toBe('tenant:create')
        ->and(Credits::balance($tenant))->toMatchArray(['period' => '2026-12-01', 'granted' => 10_000_000]);

    // Тенант, створений до 1.5.1 (без ліміту): demo:seed додає типовий, наявний не змінює.
    $this->artisan('demo:seed', ['--owner-phone' => '+380671112288', '--slug' => 'olena-nails'])->expectsOutputToContain('ліміт кредитів')->assertSuccessful();
    $this->artisan('demo:seed', ['--owner-phone' => '+380671112288', '--slug' => 'olena-nails'])->doesntExpectOutputToContain('ліміт кредитів')->assertSuccessful();

    expect(allowanceHistory($this->tenant))->toHaveCount(1)
        ->and(allowanceHistory($this->tenant)[0]->set_by)->toBe('demo:seed');
});
