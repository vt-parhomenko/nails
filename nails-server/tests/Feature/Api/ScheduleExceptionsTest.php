<?php

use App\Modules\Scheduling\Actions\CreateScheduleException;
use App\Modules\Scheduling\Data\NewScheduleException;
use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\ExceptionSource;
use App\Modules\Scheduling\Enums\IntervalKind;
use App\Modules\Scheduling\Events\ScheduleChanged;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Schema\Seed;

/*
 * Винятки розкладу (задача 1.2.2, арх. 4.4, 6.2, 7.4): GET/POST/PATCH/DELETE /staff/{id}/schedule/exceptions —
 * усі режими, правила інтервалів, If-Match, пріоритет пізнішого винятку, календар і вікна сторінки запису,
 * приклад «наступного тижня працюю пн, ср, чт…» (окремий виняток на кожну дату), права в студії, ізоляція тенантів,
 * журнал, calendar_version і ScheduleChanged.
 *
 * «Зараз» — пн 07.12.2026 08:00 за Києвом. Студія: майстриня «Олена» (без користувача, шаблон пн–пт 09:00–18:00
 * з 01.01.2026, приймає онлайн-запис), власниця й майстриня «Ірина» з членствами.
 */

beforeEach(function () {
    Event::fake([ScheduleChanged::class]);
    CarbonImmutable::setTestNow(CarbonImmutable::parse(PublicApi::NOW, 'UTC'));
    PublicApi::fakeTurnstile();

    $this->fixture = PublicApi::tenant(['mode' => 'studio']);
    $this->owner = MasterApi::member('owner', tenantId: $this->fixture['tenant'], name: 'Власниця');
    $this->master = MasterApi::member('master', tenantId: $this->fixture['tenant'], name: 'Ірина');
    $this->token = MasterApi::token($this->owner['user'], $this->fixture['tenant']);
    $this->masterToken = MasterApi::token($this->master['user'], $this->fixture['tenant']);
    $this->olena = $this->fixture['staff'];
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function exceptionApi(object $test, string $method, string $uri, array $body = [], array $headers = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();

    return $test->withToken($token ?? $test->token)->json($method, $uri, $body, $headers);
}

/**
 * @param  array<string, mixed>  $body
 */
function createException(object $test, array $body, ?string $staffId = null, ?string $token = null): TestResponse
{
    return exceptionApi($test, 'POST', '/api/v1/staff/'.($staffId ?? $test->olena).'/schedule/exceptions', $body, token: $token);
}

/**
 * Робочий час і перерви дня в календарі майстра: ['work' => ['09:00-18:00'], 'breaks' => […]] за Києвом.
 *
 * @return array{work: list<string>, breaks: list<string>}
 */
function calendarDay(object $test, string $date, ?string $staffId = null): array
{
    app('auth')->forgetGuards();
    $day = $test->withToken($test->token)
        ->getJson('/api/v1/calendar?'.http_build_query(['from' => $date, 'to' => $date, 'staff' => $staffId ?? $test->olena]))
        ->assertOk()
        ->json('data.days.0.staff.0');
    $format = fn (array $ranges): array => array_map(fn (array $r): string => substr($r['start'], 11, 5).'-'.substr($r['end'], 11, 5), $ranges);

    return ['work' => $format($day['work_intervals']), 'breaks' => $format($day['breaks'])];
}

/**
 * @return list<string> HH:MM вікон сторінки запису на дату
 */
function exceptionSlotTimes(object $test, string $date): array
{
    $response = $test->getJson("/api/public/v1/{$test->fixture['slug']}/availability/slots?".http_build_query([
        'service' => $test->fixture['service'], 'staff' => $test->olena, 'date' => $date,
    ]))->assertOk();

    return array_map(fn (array $slot) => substr($slot['start'], 11, 5), $response->json('data.slots'));
}

describe('create and read', function () {
    it('creates a day off that closes the day for clients and in the calendar', function () {
        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off', 'note' => ' лікар '])
            ->assertCreated()
            ->assertJsonPath('data.staff_id', $this->olena)
            ->assertJsonPath('data.date_from', PublicApi::TUESDAY)
            ->assertJsonPath('data.date_to', PublicApi::TUESDAY)
            ->assertJsonPath('data.mode', 'day_off')
            ->assertJsonPath('data.note', 'лікар')
            ->assertJsonPath('data.source', 'manual')
            ->assertJsonPath('data.intervals', [])
            ->assertJsonPath('data.version', 1)
            ->assertJson(fn ($json) => $json->where('data.created_at', fn (string $at) => preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\+02:00$/', $at) === 1)->etc());

        expect(calendarDay($this, PublicApi::TUESDAY))->toBe(['work' => [], 'breaks' => []])
            ->and(calendarDay($this, '2026-12-09')['work'])->toBe(['09:00-18:00'])
            ->and(exceptionSlotTimes($this, PublicApi::TUESDAY))->toBe([])
            ->and((int) Seed::db()->table('tenants')->where('id', $this->fixture['tenant'])->value('calendar_version'))->toBe(1);

        // Запис клієнта на закритий день — 409 з альтернативами на інші дні: час ніхто не займав, він не пропонується.
        $this->postJson("/api/public/v1/{$this->fixture['slug']}/bookings", PublicApi::booking($this->fixture, PublicApi::TUESDAY.' 10:00'), ['Idempotency-Key' => PublicApi::key()])
            ->assertConflict()
            ->assertJsonPath('code', 'slot_not_offered');

        $row = Seed::db()->table('schedule_exceptions')->sole();
        expect($row)->created_by_type->toBe('staff')->created_by_user_id->toBe($this->owner['user']);

        $log = Seed::db()->table('action_log')->sole();
        expect($log)
            ->operation->toBe('schedule_exception.create')
            ->entity_type->toBe('schedule_exception')
            ->entity_id->toBe($row->id)
            ->actor_id->toBe($this->owner['staff'])
            ->version_after->toBe(1)
            ->and(json_decode($log->after, true))->toEqual([
                'staff_id' => $this->olena, 'date_from' => PublicApi::TUESDAY, 'date_to' => PublicApi::TUESDAY,
                'mode' => 'day_off', 'note' => 'лікар', 'source' => 'manual', 'intervals' => [],
            ]);

        Event::assertDispatched(ScheduleChanged::class, fn (ScheduleChanged $e) => $e->staffId === $this->olena
            && $e->slug === $this->fixture['slug'] && $e->fromDate === PublicApi::TUESDAY && $e->toDate === PublicApi::TUESDAY);
    });

    it('replaces the working hours of a period with rows for every day and for a weekday', function () {
        createException($this, [
            'date_from' => '2026-12-14',
            'date_to' => '2026-12-20',
            'mode' => 'replace',
            'intervals' => [
                ['weekday' => null, 'start' => '10:00', 'end' => '16:00'],
                ['weekday' => null, 'start' => '12:00', 'end' => '12:30', 'kind' => 'break'],
                ['weekday' => 6, 'start' => '17:00', 'end' => '19:00'],
            ],
        ])
            ->assertCreated()
            ->assertJsonPath('data.intervals.0', ['weekday' => null, 'start' => '10:00', 'end' => '16:00', 'kind' => 'work'])
            ->assertJsonPath('data.intervals.1', ['weekday' => null, 'start' => '12:00', 'end' => '12:30', 'kind' => 'break']);

        expect(calendarDay($this, '2026-12-14'))->toBe(['work' => ['10:00-12:00', '12:30-16:00'], 'breaks' => ['12:00-12:30']])
            // Субота за шаблоном вихідна, тут — щоденні рядки плюс рядок суботи.
            ->and(calendarDay($this, '2026-12-19'))->toBe(['work' => ['10:00-12:00', '12:30-16:00', '17:00-19:00'], 'breaks' => ['12:00-12:30']])
            ->and(calendarDay($this, '2026-12-21')['work'])->toBe(['09:00-18:00'])
            ->and(exceptionSlotTimes($this, '2026-12-15'))->toBe(['10:00', '11:00', '12:30', '13:30', '14:30']);
    });

    it('adds working time and one-off breaks, defaulting the interval kind to the mode', function () {
        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'add_work', 'intervals' => [['start' => '18:00', 'end' => '20:00']]])
            ->assertCreated()
            ->assertJsonPath('data.intervals.0.kind', 'work');
        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'add_break', 'intervals' => [['start' => '14:00', 'end' => '15:00']]])
            ->assertCreated()
            ->assertJsonPath('data.intervals.0.kind', 'break');

        expect(calendarDay($this, PublicApi::TUESDAY))->toBe(['work' => ['09:00-14:00', '15:00-20:00'], 'breaks' => ['14:00-15:00']])
            ->and(exceptionSlotTimes($this, PublicApi::TUESDAY))
            ->toBe(['09:00', '10:00', '11:00', '12:00', '13:00', '15:00', '16:00', '17:00', '18:00', '19:00']);
    });

    it('lets the later exception on the same date win', function () {
        createException($this, ['date_from' => PublicApi::TUESDAY, 'date_to' => '2026-12-11', 'mode' => 'day_off'])->assertCreated();
        createException($this, ['date_from' => '2026-12-10', 'mode' => 'replace', 'intervals' => [['start' => '12:00', 'end' => '16:00']]])->assertCreated();

        expect(calendarDay($this, '2026-12-09')['work'])->toBe([])
            ->and(calendarDay($this, '2026-12-10')['work'])->toBe(['12:00-16:00'])
            ->and(calendarDay($this, '2026-12-11')['work'])->toBe([]);

        // Ще пізніший вихідний на 10.12 знову закриває день.
        createException($this, ['date_from' => '2026-12-10', 'mode' => 'day_off'])->assertCreated();
        expect(calendarDay($this, '2026-12-10')['work'])->toBe([]);
    });

    it('lists the exceptions touching a period by start date and then creation order', function () {
        $long = createException($this, ['date_from' => PublicApi::TUESDAY, 'date_to' => '2026-12-20', 'mode' => 'day_off'])->json('data.id');
        $later = createException($this, ['date_from' => '2026-12-10', 'mode' => 'add_work', 'intervals' => [['start' => '18:00', 'end' => '19:00']]])->json('data.id');
        $first = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'add_break', 'intervals' => [['start' => '10:00', 'end' => '11:00']]])->json('data.id');
        createException($this, ['date_from' => '2027-01-10', 'mode' => 'day_off'])->assertCreated();

        app('auth')->forgetGuards();
        $ids = $this->withToken($this->token)->getJson("/api/v1/staff/{$this->olena}/schedule/exceptions?from=2026-12-08&to=2026-12-31")
            ->assertOk()
            ->json('data.*.id');

        expect($ids)->toBe([$long, $first, $later]);

        app('auth')->forgetGuards();
        $this->withToken($this->token)->getJson("/api/v1/staff/{$this->olena}/schedule/exceptions?from=2026-12-01&to=2027-12-31")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    });
});

describe('validation', function () {
    it('rejects exceptions that break the rules of their mode or dates', function (array $body, string $field) {
        createException($this, $body)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'validation_failed')
            ->assertJsonValidationErrors([$field]);

        expect(Seed::db()->table('schedule_exceptions')->count())->toBe(0);
    })->with([
        'no mode' => [['date_from' => PublicApi::TUESDAY], 'mode'],
        'unknown mode' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'vacation'], 'mode'],
        'date in the past' => [['date_from' => '2026-12-06', 'mode' => 'day_off'], 'date_from'],
        'end before start' => [['date_from' => '2026-12-10', 'date_to' => '2026-12-09', 'mode' => 'day_off'], 'date_to'],
        'longer than a year' => [['date_from' => PublicApi::TUESDAY, 'date_to' => '2027-12-09', 'mode' => 'day_off'], 'date_to'],
        'day off with intervals' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off', 'intervals' => [['start' => '10:00', 'end' => '11:00']]], 'intervals'],
        'extra work without intervals' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'add_work'], 'intervals'],
        'extra work with a break' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'add_work', 'intervals' => [['start' => '18:00', 'end' => '19:00', 'kind' => 'break']]], 'intervals.0.kind'],
        'one-off break with work' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'add_break', 'intervals' => [['start' => '14:00', 'end' => '15:00', 'kind' => 'work']]], 'intervals.0.kind'],
        'replace with a break outside work' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'replace', 'intervals' => [
            ['start' => '10:00', 'end' => '14:00'],
            ['start' => '14:00', 'end' => '15:00', 'kind' => 'break'],
        ]], 'intervals.1'],
        'every day overlapping a weekday row' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'replace', 'intervals' => [
            ['weekday' => null, 'start' => '10:00', 'end' => '18:00'],
            ['weekday' => 5, 'start' => '13:00', 'end' => '17:00'],
        ]], 'intervals.1'],
        'end before start of an interval' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'add_break', 'intervals' => [['start' => '15:00', 'end' => '14:00']]], 'intervals.0.end'],
        'note with a line break' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off', 'note' => "лікар\nо 10"], 'note'],
        'note too long' => [['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off', 'note' => str_repeat('а', 201)], 'note'],
    ]);
});

describe('change and delete', function () {
    it('changes an exception with If-Match and writes the change to the log', function () {
        $id = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'add_break', 'note' => 'зайнята',
            'intervals' => [['start' => '14:00', 'end' => '15:00']]])->json('data.id');
        $uri = "/api/v1/staff/{$this->olena}/schedule/exceptions/{$id}";

        exceptionApi($this, 'PATCH', $uri, ['date_to' => '2026-12-09'])->assertStatus(428)->assertJsonPath('code', 'precondition_required');
        exceptionApi($this, 'PATCH', $uri, ['date_to' => '2026-12-09'], ['If-Match' => '2'])->assertStatus(412)->assertJsonPath('code', 'version_mismatch');

        exceptionApi($this, 'PATCH', $uri, ['date_to' => '2026-12-09', 'intervals' => [['start' => '16:00', 'end' => '17:00']], 'note' => null], ['If-Match' => '1'])
            ->assertOk()
            ->assertJsonPath('data.date_to', '2026-12-09')
            ->assertJsonPath('data.mode', 'add_break')
            ->assertJsonPath('data.intervals', [['weekday' => null, 'start' => '16:00', 'end' => '17:00', 'kind' => 'break']])
            ->assertJsonPath('data.note', null)
            ->assertJsonPath('data.version', 2);

        expect(calendarDay($this, '2026-12-09')['breaks'])->toBe(['16:00-17:00']);

        $log = Seed::db()->table('action_log')->where('operation', 'schedule_exception.update')->sole();
        expect(json_decode($log->before, true))->toEqual([
            'date_to' => PublicApi::TUESDAY, 'note' => 'зайнята',
            'intervals' => [['weekday' => null, 'start' => '14:00', 'end' => '15:00', 'kind' => 'break']],
        ])->and($log->version_after)->toBe(2);

        // Без змін — та сама версія, без журналу.
        exceptionApi($this, 'PATCH', $uri, ['date_to' => '2026-12-09'], ['If-Match' => '2'])->assertOk()->assertJsonPath('data.version', 2);
        expect(Seed::db()->table('action_log')->where('operation', 'schedule_exception.update')->count())->toBe(1);
        Event::assertDispatchedTimes(ScheduleChanged::class, 2);
    });

    it('checks the whole exception after a change of mode', function () {
        $id = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'replace', 'intervals' => [['start' => '10:00', 'end' => '14:00']]])->json('data.id');
        $uri = "/api/v1/staff/{$this->olena}/schedule/exceptions/{$id}";

        exceptionApi($this, 'PATCH', $uri, ['mode' => 'day_off'], ['If-Match' => '1'])->assertUnprocessable()->assertJsonValidationErrors(['intervals']);
        exceptionApi($this, 'PATCH', $uri, ['date_from' => '2026-12-01'], ['If-Match' => '1'])->assertUnprocessable()->assertJsonValidationErrors(['date_from']);
        exceptionApi($this, 'PATCH', $uri, ['mode' => 'day_off', 'intervals' => []], ['If-Match' => '1'])->assertOk()->assertJsonPath('data.mode', 'day_off');

        expect(calendarDay($this, PublicApi::TUESDAY)['work'])->toBe([]);
    });

    it('deletes an exception and returns the day to the template', function () {
        $id = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'])->json('data.id');
        $uri = "/api/v1/staff/{$this->olena}/schedule/exceptions/{$id}";

        exceptionApi($this, 'DELETE', $uri)->assertNoContent();
        exceptionApi($this, 'DELETE', $uri)->assertNotFound();

        expect(calendarDay($this, PublicApi::TUESDAY)['work'])->toBe(['09:00-18:00'])
            ->and(Seed::db()->table('schedule_exceptions')->count())->toBe(0)
            ->and(json_decode(Seed::db()->table('action_log')->where('operation', 'schedule_exception.delete')->sole()->before, true)['mode'])->toBe('day_off')
            ->and((int) Seed::db()->table('tenants')->where('id', $this->fixture['tenant'])->value('calendar_version'))->toBe(2);
    });
});

it('turns «next week I work Mon, Wed, Thu 10 to 6 and Friday from lunch to 5» into one exception per enabled date', function () {
    // Як виконає картку агента PlanExecutor (арх. 8.5.7): кожен увімкнений день — окремий пункт і окремий виняток;
    // вівторок 08.12 майстер вимкнув у картці — винятку немає, день лишається за шаблоном. Сб і нд уже вихідні.
    $days = [
        '2026-12-07' => [['10:00', '18:00', 'work'], ['13:00', '14:00', 'break']],
        '2026-12-09' => [['10:00', '18:00', 'work'], ['13:00', '14:00', 'break']],
        '2026-12-10' => [['10:00', '18:00', 'work'], ['13:00', '14:00', 'break']],
        '2026-12-11' => [['14:00', '17:00', 'work']],
    ];

    app(TenantDb::class)->run($this->fixture['tenant'], function (Connection $db) use ($days) {
        foreach ($days as $date => $rows) {
            app(CreateScheduleException::class)->handle($db, $this->fixture['tenant'], $this->olena, new NewScheduleException(
                dateFrom: $date,
                dateTo: $date,
                mode: ExceptionMode::Replace,
                intervals: array_map(fn (array $r) => new ScheduleInterval(null, $r[0], $r[1], IntervalKind::from($r[2])), $rows),
                source: ExceptionSource::Agent,
            ), ActorKind::MasterAgent, $this->owner['staff'], $this->owner['user']);
        }
    });

    $exceptions = Seed::db()->table('schedule_exceptions')->orderBy('date_from')->get();
    expect($exceptions)->toHaveCount(4)
        ->and($exceptions->every(fn ($e) => $e->date_from === $e->date_to && $e->source === 'agent' && $e->created_by_type === 'master_agent'))->toBeTrue()
        ->and(calendarDay($this, '2026-12-07'))->toBe(['work' => ['10:00-13:00', '14:00-18:00'], 'breaks' => ['13:00-14:00']])
        ->and(calendarDay($this, '2026-12-08'))->toBe(['work' => ['09:00-18:00'], 'breaks' => []])
        ->and(calendarDay($this, '2026-12-11'))->toBe(['work' => ['14:00-17:00'], 'breaks' => []])
        ->and(calendarDay($this, '2026-12-12'))->toBe(['work' => [], 'breaks' => []]);

    // Відкат чи редагування зачіпає лише свій день.
    $wednesday = $exceptions->firstWhere('date_from', '2026-12-09');
    exceptionApi($this, 'DELETE', "/api/v1/staff/{$this->olena}/schedule/exceptions/{$wednesday->id}")->assertNoContent();

    expect(calendarDay($this, '2026-12-09')['work'])->toBe(['09:00-18:00'])
        ->and(calendarDay($this, '2026-12-10')['work'])->toBe(['10:00-13:00', '14:00-18:00']);
});

describe('access', function () {
    it('lets a studio master manage only their own exceptions', function () {
        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'], $this->master['staff'], $this->masterToken)->assertCreated();
        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'], token: $this->masterToken)->assertForbidden();

        $id = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'])->json('data.id');
        exceptionApi($this, 'DELETE', "/api/v1/staff/{$this->olena}/schedule/exceptions/{$id}", token: $this->masterToken)->assertForbidden();
        // Чужий виняток через свій шлях — 404.
        exceptionApi($this, 'DELETE', "/api/v1/staff/{$this->master['staff']}/schedule/exceptions/{$id}", token: $this->masterToken)->assertNotFound();
        exceptionApi($this, 'PATCH', "/api/v1/staff/{$this->master['staff']}/schedule/exceptions/{$id}", ['note' => 'x'], ['If-Match' => '1'], $this->masterToken)->assertNotFound();

        expect(Seed::db()->table('schedule_exceptions')->count())->toBe(2);
    });

    it('does not reach the exceptions of another tenant', function () {
        $other = PublicApi::tenant();
        $otherOwner = MasterApi::member('owner', tenantId: $other['tenant']);
        $otherToken = MasterApi::token($otherOwner['user'], $other['tenant']);
        $foreign = createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'], $other['staff'], $otherToken)->assertCreated()->json('data.id');

        createException($this, ['date_from' => PublicApi::TUESDAY, 'mode' => 'day_off'], $other['staff'])->assertNotFound();
        exceptionApi($this, 'DELETE', "/api/v1/staff/{$this->olena}/schedule/exceptions/{$foreign}")->assertNotFound();
        app('auth')->forgetGuards();
        $this->withToken($this->token)->getJson("/api/v1/staff/{$other['staff']}/schedule/exceptions?from=2026-12-01&to=2026-12-31")->assertNotFound();

        expect(Seed::db()->table('schedule_exceptions')->where('tenant_id', $other['tenant'])->count())->toBe(1);
    });
});
