<?php

use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Notifications\Contracts\StaffPush;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Billing\FakeStaffPush;

/*
 * Звіт про витрати майстру (арх. 9.5, задача 1.5.1, критерій «звіт приходить за розкладом і не містить сум у гривнях чи
 * доларах»): reports:usage-staff о 09:00 за Києвом — щопонеділка за поточний місяць і 1 числа підсумок минулого; запис у
 * стрічці й push власниці (у студії — лише власниці), лише відсотки. Фікстура — штучні виклики AI (LLM, STT) і SMS у
 * гривнях за курсом НБУ.
 */

beforeEach(function () {
    // Понеділок.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 08:00', 'Europe/Kyiv'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Марія');
    $this->tenant = $this->owner['tenant'];
    $this->push = new FakeStaffPush;
    $this->app->instance(StaffPush::class, $this->push);
    // Push — лише за прапорцем (задача 2.1.3): тут перевіряємо, що саме піде на пристрій.
    config(['notifications.push.enabled' => true]);

    Credits::allowance($this->tenant, monthlyUsd: '10');
    Credits::rate('2026-12-07', '41.25');
    Credits::use($this->tenant, 1_500_000);                                                  // LLM, $1.50
    Credits::use($this->tenant, 300_000, kind: UsageKind::Stt, purpose: UsagePurpose::Stt);  // STT, $0.30
    // SMS: 41.25 ₴ за курсом 41.25 = $1.00.
    app(CostMeter::class)->record(new UsageRecord($this->tenant, UsageKind::Sms, UsagePurpose::Reminder, 'turbosms', 'sms-report', costNative: '41.25', currency: 'UAH', smsSegments: 30));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00', 'Europe/Kyiv'));
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @return list<object> */
function usageReports(string $tenant): array
{
    return DB::connection('pgsql_migrator')->table('staff_notifications')->where('tenant_id', $tenant)->where('type', 'usage.report')->orderBy('id')->get()->all();
}

/** Текст звіту не містить сум: ні валют, ні чисел, крім відсотків. */
function expectNoMoney(string $text): void
{
    expect($text)->not->toMatch('/₴|грн|гривн|\$|USD|UAH|долар|коп|цент|кредит[а-яі]* \d/iu');
    preg_match_all('/\d+(?:[.,]\d+)?(%?)/u', $text, $numbers, PREG_SET_ORDER);

    foreach ($numbers as $number) {
        expect($number[1])->toBe('%', "«{$number[0]}» у «{$text}» — не відсоток");
    }
}

it('sends the weekly report on Monday at 09:00 in percent only, to the owner', function () {
    $this->artisan('reports:usage-staff')->assertSuccessful();

    $reports = usageReports($this->tenant);
    $data = json_decode((string) $reports[0]->data, true);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->user_id)->toBe($this->owner['user'])
        ->and($reports[0]->title)->toBe('Кредити AI і SMS: залишилось 72%')
        ->and($reports[0]->body)->toBe('За грудень використано: AI — 18%, SMS — 10%. Залишок 72% до кінця місяця.')
        // jsonb не зберігає порядок ключів.
        ->and($data)->toEqual([
            'kind' => 'weekly', 'period' => '2026-12', 'remaining_percent' => 72, 'used_percent' => 28,
            'ai_percent' => 18, 'sms_percent' => 10, 'other_percent' => 0,
        ])
        ->and($this->push->sent)->toHaveCount(1)
        ->and($this->push->sent[0]->type->value)->toBe('usage.report')
        ->and($this->push->sent[0]->userId)->toBe($this->owner['user'])
        ->and($this->push->sent[0]->body)->toBe($reports[0]->body);

    expectNoMoney($reports[0]->title);
    expectNoMoney($reports[0]->body);
    expectNoMoney($this->push->sent[0]->title.' '.$this->push->sent[0]->body);
    // У даних — лише відсотки (0–100) і місяць, без сум.
    expect(array_diff_key($data, array_flip(['kind', 'period'])))->each->toBeInt()->toBeLessThanOrEqual(100);
});

it('sends the summary of the past month on the 1st', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-01 09:00', 'Europe/Kyiv'));

    $this->artisan('reports:usage-staff')->assertSuccessful();

    $reports = usageReports($this->tenant);

    expect($reports)->toHaveCount(1)
        ->and($reports[0]->title)->toBe('Підсумок кредитів за грудень')
        ->and($reports[0]->body)->toBe('Використано 28%: AI — 18%, SMS — 10%. Новий обсяг на цей місяць уже нараховано.')
        ->and(json_decode((string) $reports[0]->data, true))->toMatchArray(['kind' => 'monthly', 'period' => '2026-12', 'used_percent' => 28])
        // Звіт сам перевів тенанта в новий місяць.
        ->and(Credits::balance($this->tenant))->toMatchArray(['period' => '2027-01-01', 'spent' => 0]);

    expectNoMoney($reports[0]->title.' '.$reports[0]->body);
});

it('sends only the summary when the 1st is a Monday', function () {
    // 1 березня 2027 — понеділок.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-03-01 09:00', 'Europe/Kyiv'));
    Credits::allowance($this->tenant, monthlyUsd: '10');

    $this->artisan('reports:usage-staff')->expectsOutputToContain('monthly')->assertSuccessful();
});

it('sends nothing on other days, and the same report only once a day', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 09:00', 'Europe/Kyiv'));
    $this->artisan('reports:usage-staff')->expectsOutputToContain('No usage report today')->assertSuccessful();
    expect(usageReports($this->tenant))->toBe([]);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-14 09:00', 'Europe/Kyiv'));
    $this->artisan('reports:usage-staff')->assertSuccessful();
    $this->artisan('reports:usage-staff')->assertSuccessful();

    expect(usageReports($this->tenant))->toHaveCount(1)
        ->and($this->push->sent)->toHaveCount(1);
});

it('sends a report on demand with --kind and mentions other paid services only when there are any', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 11:00', 'Europe/Kyiv'));
    Credits::use($this->tenant, 500_000, kind: UsageKind::Other, purpose: UsagePurpose::Other);

    $this->artisan('reports:usage-staff --kind=weekly')->assertSuccessful();
    $this->artisan('reports:usage-staff --kind=daily')->assertExitCode(2);

    expect(usageReports($this->tenant)[0]->body)->toBe('За грудень використано: AI — 18%, SMS — 10%. Залишок 67% до кінця місяця. Інші платні послуги — 5%.');
});

it('reports only active tenants with credits', function () {
    $withoutCredits = MasterApi::member('owner')['tenant'];
    $suspended = MasterApi::member('owner', ['status' => 'suspended'])['tenant'];
    Credits::allowance($suspended);

    $this->artisan('reports:usage-staff')->expectsOutputToContain('for 1 tenant(s)')->assertSuccessful();

    expect(usageReports($withoutCredits))->toBe([])
        ->and(usageReports($suspended))->toBe([]);
});
