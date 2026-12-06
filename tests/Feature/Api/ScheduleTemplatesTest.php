<?php

use App\Modules\Scheduling\Events\ScheduleChanged;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Тижневий шаблон майстра (задача 1.2.2, арх. 4.4, 7.4): GET/PUT /staff/{id}/schedule/templates — версії з дати,
 * закриття попередньої, заміна майбутніх, правила інтервалів, права в студії, ізоляція тенантів, журнал,
 * calendar_version і подія ScheduleChanged; нові години одразу доходять до вікон сторінки запису.
 *
 * «Зараз» — пн 07.12.2026 08:00 за Києвом. Студія: майстриня «Олена» (без користувача, шаблон пн–пт 09:00–18:00
 * з 01.01.2026, приймає онлайн-запис), власниця й майстриня «Ірина» з членствами.
 */

beforeEach(function () {
    Event::fake([ScheduleChanged::class]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));

    $this->fixture = PublicApi::tenant(['mode' => 'studio']);
    $this->owner = MasterApi::member('owner', tenantId: $this->fixture['tenant'], name: 'Власниця');
    $this->master = MasterApi::member('master', tenantId: $this->fixture['tenant'], name: 'Ірина');
    $this->token = MasterApi::token($this->owner['user'], $this->fixture['tenant']);
    $this->masterToken = MasterApi::token($this->master['user'], $this->fixture['tenant']);
    $this->olena = $this->fixture['staff'];
});

/**
 * @param  array<string, mixed>  $body
 */
function putTemplate(object $test, string $staffId, array $body, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->putJson("/api/v1/staff/{$staffId}/schedule/templates", $body);
}

function getTemplates(object $test, string $staffId, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->getJson("/api/v1/staff/{$staffId}/schedule/templates");
}

/**
 * Інтервали на дні тижня: [weekday, 'HH:MM', 'HH:MM', kind?].
 *
 * @param  list<int>  $weekdays
 * @return list<array<string, mixed>>
 */
function weekdaysAt(array $weekdays, string $start, string $end, ?string $kind = null): array
{
    return array_map(fn (int $weekday) => array_filter(
        ['weekday' => $weekday, 'start' => $start, 'end' => $end, 'kind' => $kind],
        fn ($value) => $value !== null,
    ), $weekdays);
}

function scheduleCalendarVersion(string $tenantId): int
{
    return (int) Seed::db()->table('tenants')->where('id', $tenantId)->value('calendar_version');
}

/**
 * @return list<array{valid_from: string, valid_to: string|null}>
 */
function templateVersions(string $staffId): array
{
    return Seed::db()->table('schedule_templates')->where('staff_id', $staffId)->orderBy('valid_from')
        ->get(['valid_from', 'valid_to'])->map(fn ($row) => ['valid_from' => $row->valid_from, 'valid_to' => $row->valid_to])->all();
}

/**
 * @return list<string> HH:MM вікон сторінки запису на дату
 */
function publicSlotTimes(object $test, string $date): array
{
    $response = $test->getJson("/api/public/v1/{$test->fixture['slug']}/availability/slots?".http_build_query([
        'service' => $test->fixture['service'], 'staff' => $test->olena, 'date' => $date,
    ]))->assertOk();

    return array_map(fn (array $slot) => substr($slot['start'], 11, 5), $response->json('data.slots'));
}

it('returns the current version with its intervals', function () {
    getTemplates($this, $this->olena)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.valid_from', '2026-01-01')
        ->assertJsonPath('data.0.valid_to', null)
        ->assertJsonPath('data.0.intervals.0', ['weekday' => 1, 'start' => '09:00', 'end' => '18:00', 'kind' => 'work'])
        ->assertJsonCount(5, 'data.0.intervals');
});

it('starts a new version today by default, closes the previous one and changes the booking windows', function () {
    $intervals = [
        ...weekdaysAt([1, 2, 3, 4, 5], '10:00', '19:00'),
        ...weekdaysAt([2], '13:00', '14:00', 'break'),
        ['weekday' => 6, 'start' => '10:00', 'end' => '15:00'],
    ];

    putTemplate($this, $this->olena, ['intervals' => $intervals])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.valid_from', PublicApi::MONDAY)
        ->assertJsonPath('data.0.valid_to', null)
        ->assertJsonPath('data.0.intervals.1', ['weekday' => 2, 'start' => '10:00', 'end' => '19:00', 'kind' => 'work'])
        ->assertJsonPath('data.0.intervals.2', ['weekday' => 2, 'start' => '13:00', 'end' => '14:00', 'kind' => 'break']);

    expect(templateVersions($this->olena))->toBe([
        ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-06'],
        ['valid_from' => PublicApi::MONDAY, 'valid_to' => null],
    ])
        ->and(publicSlotTimes($this, PublicApi::TUESDAY))->toBe(['10:00', '11:00', '12:00', '14:00', '15:00', '16:00', '17:00', '18:00'])
        ->and(publicSlotTimes($this, '2026-12-12'))->toBe(['10:00', '11:00', '12:00', '13:00', '14:00'])
        ->and(scheduleCalendarVersion($this->fixture['tenant']))->toBe(1);

    $log = Seed::db()->table('action_log')->where('tenant_id', $this->fixture['tenant'])->sole();
    expect($log)
        ->operation->toBe('schedule_template.set')
        ->entity_type->toBe('staff')
        ->entity_id->toBe($this->olena)
        ->actor_type->toBe('staff')
        ->actor_id->toBe($this->owner['staff'])
        ->user_id->toBe($this->owner['user'])
        ->and(json_decode($log->before, true)['versions'][0])->toMatchArray(['valid_from' => '2026-01-01', 'valid_to' => null])
        ->and(json_decode($log->after, true))->toMatchArray(['valid_from' => PublicApi::MONDAY, 'valid_to' => null]);

    Event::assertDispatched(ScheduleChanged::class, fn (ScheduleChanged $e) => $e->tenantId === $this->fixture['tenant']
        && $e->slug === $this->fixture['slug'] && $e->staffId === $this->olena
        && $e->fromDate === PublicApi::MONDAY && $e->toDate === null);
});

it('plans a version from a future date and replaces later versions with a newer plan', function () {
    putTemplate($this, $this->olena, ['valid_from' => '2026-12-14', 'intervals' => weekdaysAt([1, 2, 3], '12:00', '20:00')])
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.valid_to', '2026-12-13')
        ->assertJsonPath('data.1.valid_from', '2026-12-14');

    // До 14.12 — старий шаблон, з 14.12 — новий.
    expect(publicSlotTimes($this, PublicApi::TUESDAY))->toHaveCount(9)
        ->and(publicSlotTimes($this, '2026-12-15'))->toBe(['12:00', '13:00', '14:00', '15:00', '16:00', '17:00', '18:00', '19:00']);

    // Новіший план з 10.12 замінює версію з 14.12 і закриває чинну 09.12.
    putTemplate($this, $this->olena, ['valid_from' => '2026-12-10', 'intervals' => weekdaysAt([4, 5], '09:00', '12:00')])
        ->assertOk()
        ->assertJsonCount(2, 'data');

    expect(templateVersions($this->olena))->toBe([
        ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-09'],
        ['valid_from' => '2026-12-10', 'valid_to' => null],
    ])->and(publicSlotTimes($this, '2026-12-15'))->toBe([]);
});

it('replaces a version that starts on the same date and writes nothing when nothing changes', function () {
    putTemplate($this, $this->olena, ['intervals' => weekdaysAt([1, 2, 3, 4, 5], '10:00', '18:00')])->assertOk();
    putTemplate($this, $this->olena, ['valid_from' => PublicApi::MONDAY, 'intervals' => weekdaysAt([1, 2], '11:00', '18:00')])->assertOk();

    expect(templateVersions($this->olena))->toHaveCount(2)
        ->and(publicSlotTimes($this, PublicApi::TUESDAY)[0])->toBe('11:00');

    $version = scheduleCalendarVersion($this->fixture['tenant']);
    $logs = Seed::db()->table('action_log')->count();

    // Той самий шаблон в іншому порядку — нічого не змінюється.
    putTemplate($this, $this->olena, ['intervals' => array_reverse(weekdaysAt([1, 2], '11:00', '18:00', 'work'))])->assertOk();
    putTemplate($this, $this->olena, ['valid_from' => '2026-12-20', 'intervals' => weekdaysAt([1, 2], '11:00', '18:00')])->assertOk();

    expect(scheduleCalendarVersion($this->fixture['tenant']))->toBe($version)
        ->and(Seed::db()->table('action_log')->count())->toBe($logs)
        ->and(templateVersions($this->olena))->toHaveCount(2);
    Event::assertDispatchedTimes(ScheduleChanged::class, 2);
});

it('accepts a working day until midnight and an empty template of days off', function () {
    putTemplate($this, $this->olena, ['intervals' => [['weekday' => 2, 'start' => '20:00', 'end' => '24:00']]])
        ->assertOk()
        ->assertJsonPath('data.0.intervals.0.end', '24:00');

    putTemplate($this, $this->olena, ['valid_from' => '2026-12-21', 'intervals' => []])
        ->assertOk()
        ->assertJsonPath('data.1.intervals', []);
});

it('rejects invalid templates with field errors', function (array $body, string $field) {
    putTemplate($this, $this->olena, $body)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors([$field], 'errors');

    expect(templateVersions($this->olena))->toHaveCount(1);
})->with([
    'date in the past' => [['valid_from' => '2026-12-06', 'intervals' => []], 'valid_from'],
    'date too far' => [['valid_from' => '2029-01-01', 'intervals' => []], 'valid_from'],
    'no intervals key' => [['valid_from' => '2026-12-08'], 'intervals'],
    'no weekday' => [['intervals' => [['start' => '09:00', 'end' => '18:00']]], 'intervals.0.weekday'],
    'weekday 8' => [['intervals' => [['weekday' => 8, 'start' => '09:00', 'end' => '18:00']]], 'intervals.0.weekday'],
    'time with seconds' => [['intervals' => [['weekday' => 1, 'start' => '09:00:00', 'end' => '18:00']]], 'intervals.0.start'],
    'start at 24:00' => [['intervals' => [['weekday' => 1, 'start' => '24:00', 'end' => '24:00']]], 'intervals.0.start'],
    'end before start' => [['intervals' => [['weekday' => 1, 'start' => '18:00', 'end' => '09:00']]], 'intervals.0.end'],
    'unknown kind' => [['intervals' => [['weekday' => 1, 'start' => '09:00', 'end' => '18:00', 'kind' => 'lunch']]], 'intervals.0.kind'],
    'overlapping work' => [['intervals' => [
        ['weekday' => 1, 'start' => '09:00', 'end' => '13:00'],
        ['weekday' => 1, 'start' => '12:00', 'end' => '18:00'],
    ]], 'intervals.1'],
    'break outside work' => [['intervals' => [
        ['weekday' => 1, 'start' => '09:00', 'end' => '13:00'],
        ['weekday' => 1, 'start' => '12:30', 'end' => '13:30', 'kind' => 'break'],
    ]], 'intervals.1'],
    'break on another day' => [['intervals' => [
        ['weekday' => 1, 'start' => '09:00', 'end' => '18:00'],
        ['weekday' => 2, 'start' => '13:00', 'end' => '14:00', 'kind' => 'break'],
    ]], 'intervals.1'],
]);

it('lets a studio master change only their own schedule and the owner change anyone', function () {
    putTemplate($this, $this->master['staff'], ['intervals' => weekdaysAt([1], '10:00', '14:00')], $this->masterToken)->assertOk();
    getTemplates($this, $this->master['staff'], $this->masterToken)->assertOk()->assertJsonPath('data.0.intervals.0.start', '10:00');

    putTemplate($this, $this->olena, ['intervals' => []], $this->masterToken)->assertForbidden()->assertJsonPath('code', 'forbidden');
    getTemplates($this, $this->olena, $this->masterToken)->assertForbidden();

    putTemplate($this, $this->master['staff'], ['intervals' => weekdaysAt([2], '10:00', '14:00')])->assertOk();
    expect(Seed::db()->table('action_log')->orderBy('id')->pluck('actor_id')->all())->toBe([$this->master['staff'], $this->owner['staff']]);
});

it('does not reach the staff of another tenant or unknown staff', function () {
    $other = PublicApi::tenant();

    putTemplate($this, $other['staff'], ['intervals' => []])->assertNotFound()->assertJsonPath('code', 'not_found');
    getTemplates($this, $other['staff'])->assertNotFound();
    getTemplates($this, '00000000-0000-7000-8000-000000000000')->assertNotFound();
    getTemplates($this, 'not-a-uuid')->assertNotFound();

    expect(templateVersions($other['staff']))->toBe([['valid_from' => '2026-01-01', 'valid_to' => null]]);
});
