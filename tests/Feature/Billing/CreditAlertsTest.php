<?php

use App\Modules\Billing\Actions\GrantCredits;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Notifications\Contracts\StaffPush;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Mailer\SentMessage;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Billing\FakeStaffPush;

/*
 * Пороги кредитів (арх. 8.9, 9.3, задача 1.5.1): майстру (у студії — власниці) — запис у стрічці й push credits.low на
 * 20 %, 5 % і 0 % залишку, один раз за період; власнику системи — журнал і пошта на 80 %, 95 % і 100 % використання;
 * денний ліміт AI — одне сповіщення за добу обом. Задачі сповіщень у тестах виконуються синхронно.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio', 'slug' => 'olena-nails']);
    $this->master = MasterApi::member('master', tenantId: $this->owner['tenant'], name: 'Марія');
    $this->tenant = $this->owner['tenant'];
    $this->push = new FakeStaffPush;
    $this->app->instance(StaffPush::class, $this->push);
    // Push — лише за прапорцем (задача 2.1.3): тут перевіряємо, що саме піде на пристрій.
    config(['notifications.push.enabled' => true]);
    config(['notifications.owner_email' => 'owner@example.test']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @return list<array{type: string, user: string, data: array<string, mixed>, title: string}> */
function staffNotifications(string $tenant): array
{
    return DB::connection('pgsql_migrator')->table('staff_notifications')->where('tenant_id', $tenant)->orderBy('id')->get()
        ->map(fn (object $row): array => [
            'type' => (string) $row->type,
            'user' => (string) $row->user_id,
            'data' => json_decode((string) $row->data, true),
            'title' => (string) $row->title,
        ])->values()->all();
}

/** @return list<string> теми листів власнику системи */
function ownerMails(): array
{
    return app('mailer')->getSymfonyTransport()->messages()
        ->map(fn (SentMessage $message): string => (string) $message->getOriginalMessage()->getSubject())->values()->all();
}

it('notifies the owner at 20, 5 and 0 percent left, once each per period', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');

    Credits::use($this->tenant, 790_000);   // залишок 21 %
    expect(staffNotifications($this->tenant))->toBe([]);

    Credits::use($this->tenant, 20_000);    // 19 %
    Credits::use($this->tenant, 20_000);    // 17 % — той самий поріг
    Credits::use($this->tenant, 130_000);   // 4 %
    Credits::use($this->tenant, 50_000);    // −1 %

    $notifications = staffNotifications($this->tenant);

    expect(array_column($notifications, 'type'))->toBe(['credits.low', 'credits.low', 'credits.low'])
        ->and(array_column(array_column($notifications, 'data'), 'remaining_percent'))->toBe([20, 5, 0])
        // Лише власниці студії, не майстрині.
        ->and(array_unique(array_column($notifications, 'user')))->toBe([$this->owner['user']])
        ->and($notifications[2]['title'])->toBe('Кредити AI і SMS вичерпано')
        ->and(array_map(fn ($message) => $message->type->value, $this->push->sent))->toBe(['credits.low', 'credits.low', 'credits.low'])
        ->and(Credits::balance($this->tenant))->toMatchArray(['staff_alert' => 0, 'owner_alert' => 100]);
});

it('alerts the system owner by mail at 80, 95 and 100 percent used', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');

    Credits::use($this->tenant, 799_999);
    expect(ownerMails())->toBe([]);

    Credits::use($this->tenant, 1);          // 80 %
    Credits::use($this->tenant, 100_000);    // 90 %
    Credits::use($this->tenant, 60_000);     // 96 %
    Credits::use($this->tenant, 40_000);     // 100 %
    Credits::use($this->tenant, 1_000);      // понад 100 % — уже надіслано

    expect(ownerMails())->toBe([
        'Кредити тенанта olena-nails: використано 80%',
        'Кредити тенанта olena-nails: використано 95%',
        'Кредити тенанта olena-nails: використано 100%',
    ]);
});

it('keeps owner alerts in the log only without an address', function () {
    config(['notifications.owner_email' => null]);
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');

    Credits::use($this->tenant, 900_000);

    expect(ownerMails())->toBe([])
        ->and(Credits::balance($this->tenant)['owner_alert'])->toBe(80);
});

it('notifies about the daily AI limit once a day, and again the next day', function () {
    Credits::allowance($this->tenant, monthlyUsd: '10', dailyAiUsd: '0.01');

    Credits::use($this->tenant, 9_000);
    Credits::use($this->tenant, 1_000, kind: UsageKind::Stt, purpose: UsagePurpose::Stt);   // 10 000 — ліміт
    Credits::use($this->tenant, 500);

    // Відмова вже після сповіщення нового не дає.
    try {
        app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 1));
    } catch (Throwable) {
    }

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 09:00', 'Europe/Kyiv'));
    // Нова доба: виклик, більший за весь денний ліміт, відхилено, але ліміт не вичерпано — сповіщення немає.
    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 10_001)))
        ->toThrow(DailyAiLimitExceeded::class);
    // Ліміт не досягнуто записом, але від нього лишилася крихта (4 %), і виклик у неї не влазить, — «ліміт вичерпано».
    Credits::use($this->tenant, 9_600);
    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 500)))
        ->toThrow(DailyAiLimitExceeded::class);

    $daily = array_values(array_filter(staffNotifications($this->tenant), fn (array $row): bool => $row['data']['reason'] === 'ai_daily_limit'));

    expect(array_column(array_column($daily, 'data'), 'day'))->toBe(['2026-12-15', '2026-12-16'])
        ->and($daily[0]['title'])->toBe('Денний ліміт AI вичерпано')
        ->and(ownerMails())->toBe([
            'Денний ліміт AI тенанта olena-nails вичерпано',
            'Денний ліміт AI тенанта olena-nails вичерпано',
        ]);
});

it('treats a refused call as exhausted credits even with a crumb left', function () {
    Credits::allowance($this->tenant, monthlyUsd: '0.1', dailyAiUsd: '100');
    Credits::use($this->tenant, 99_000);

    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 5_000)))
        ->toThrow(InsufficientCredits::class)
        // 1 % залишку — одразу найглибший пройдений поріг (5 %), відмова — 0 %.
        ->and(array_column(array_column(staffNotifications($this->tenant), 'data'), 'remaining_percent'))->toBe([5, 0])
        ->and(ownerMails())->toContain('Кредити тенанта olena-nails: використано 100%');
});

it('keeps the real thresholds when a call is refused for an estimate bigger than the credits left above 5 percent', function () {
    // Сценарій приймання 1.5.1: $10, витрачено $7.90 (залишок 21 %), SMS з оцінкою $2.50 не влазить.
    Credits::allowance($this->tenant, monthlyUsd: '10', dailyAiUsd: '100');
    Credits::use($this->tenant, 7_900_000);

    expect(fn () => app(CostMeter::class)->check($this->tenant, new UsageCharge(UsageKind::Sms, UsagePurpose::Reminder, 2_500_000)))
        ->toThrow(InsufficientCredits::class)
        // Це завелика оцінка, а не вичерпання: ні «вичерпано» майстру, ні 100 % власнику системи.
        ->and(staffNotifications($this->tenant))->toBe([])
        ->and(ownerMails())->toBe([])
        ->and(Credits::balance($this->tenant))->toMatchArray(['staff_alert' => null, 'owner_alert' => null]);

    Credits::use($this->tenant, 200_000);     // 19 % → 20, і 81 % використано → 80
    Credits::use($this->tenant, 1_500_000);   // 4 % → 5, 96 % → 95
    Credits::use($this->tenant, 400_000);     // 0 % → 0, 100 %

    expect(array_column(array_column(staffNotifications($this->tenant), 'data'), 'remaining_percent'))->toBe([20, 5, 0])
        ->and(ownerMails())->toBe([
            'Кредити тенанта olena-nails: використано 80%',
            'Кредити тенанта olena-nails: використано 95%',
            'Кредити тенанта olena-nails: використано 100%',
        ]);
});

it('keeps exhausted after a refusal in the critical zone while small calls still pass, until the credits grow', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');
    Credits::use($this->tenant, 970_000);   // 3 % → 5
    $meter = app(CostMeter::class);

    expect(fn () => $meter->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 50_000)))->toThrow(InsufficientCredits::class);
    // Дрібний виклик ще проходить, але позначку «вичерпано» він не знімає, а наступна відмова не повторює сповіщення.
    $meter->check($this->tenant, new UsageCharge(UsageKind::Sms, UsagePurpose::Reminder, 1_000));
    Credits::use($this->tenant, 1_000, kind: UsageKind::Sms, purpose: UsagePurpose::Reminder);
    expect(fn () => $meter->check($this->tenant, new UsageCharge(UsageKind::Llm, UsagePurpose::MasterAgent, 50_000)))->toThrow(InsufficientCredits::class);

    expect(array_column(array_column(staffNotifications($this->tenant), 'data'), 'remaining_percent'))->toBe([5, 0])
        ->and(Credits::balance($this->tenant))->toMatchArray(['staff_alert' => 0, 'owner_alert' => 100]);

    // Поповнення: залишок 1 029 000 з 2 000 000 (51 %) — пороги знову «озброєно».
    app(TenantDb::class)->run($this->tenant, fn (Connection $db) => app(GrantCredits::class)
        ->handle($db, $this->tenant, 1_000_000, 'test', 'test', CarbonImmutable::now()));

    expect(Credits::balance($this->tenant))->toMatchArray(['staff_alert' => null, 'owner_alert' => null]);
});

it('arms the passed thresholds again after a grant, and resets them in a new period', function () {
    Credits::allowance($this->tenant, monthlyUsd: '1', dailyAiUsd: '100');
    Credits::use($this->tenant, 850_000);   // 15 % → 20

    app(TenantDb::class)->run($this->tenant, fn (Connection $db) => app(GrantCredits::class)
        ->handle($db, $this->tenant, 1_000_000, 'test', 'test', CarbonImmutable::now()));
    expect(Credits::balance($this->tenant))->toMatchArray(['granted' => 2_000_000, 'staff_alert' => null, 'owner_alert' => null]);

    Credits::use($this->tenant, 800_000);   // 1 650 000 / 2 000 000 — 17,5 % → 20 знову

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-03 10:00', 'Europe/Kyiv'));
    Credits::use($this->tenant, 810_000);   // новий місяць: 19 % → 20 утретє

    expect(array_column(array_column(staffNotifications($this->tenant), 'data'), 'remaining_percent'))->toBe([20, 20, 20])
        ->and(Credits::balance($this->tenant))->toMatchArray(['period' => '2027-01-01', 'staff_alert' => 20, 'owner_alert' => 80]);
});
