<?php

use App\Platform\Realtime\CalendarChanged;
use App\Platform\Realtime\PublishRealtimeUpdate;
use App\Platform\Tenancy\Jobs\SystemJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Api\MasterApi;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * calendar.changed {from, to} після коміту змін записів і розкладу (задача 1.2.11, арх. 7.7): у топіки зачеплених
 * майстрів, одна публікація на зміну, через задачу черги notifications; відкочена зміна нічого не публікує.
 *
 * Студія: власниця й майстриня Марія, обидві пн–пт 09:00–18:00. «Зараз» — пн 07.12.2026 08:00 за Києвом.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member('owner', ['mode' => 'studio']);
    $this->tenant = $this->owner['tenant'];
    $this->master = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
    Seed::bookingRules($this->tenant);
    foreach ([$this->owner['staff'], $this->master['staff']] as $staff) {
        Seed::weeklyTemplate($this->tenant, $staff, '2026-12-01', null, array_map(fn (int $day) => [$day, '09:00', '18:00', 'work'], [1, 2, 3, 4, 5]));
    }
    $this->service = Seed::service($this->tenant, 60);
    $this->client = Seed::client($this->tenant, '+380671112233');
    $this->ownerToken = MasterApi::token($this->owner['user'], $this->tenant);
    $this->masterToken = MasterApi::token($this->master['user'], $this->tenant);
    $this->published = RecordingRealtimePublisher::bind();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function rtCalendarApi(object $test, string $method, string $uri, array $body = [], ?string $token = null, array $headers = []): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->ownerToken)->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

function rtStaffTopic(object $test, string $staffId): string
{
    return "https://example.ua/rt/t/{$test->tenant}/s/{$staffId}";
}

it('publishes calendar.changed to the master of a new appointment after the commit', function () {
    rtCalendarApi($this, 'POST', 'appointments', [
        'client_id' => $this->client,
        'service_id' => $this->service,
        'staff_id' => $this->master['staff'],
        'start' => '2026-12-08T10:00:00+02:00',
    ], headers: ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect($this->published->summary())->toBe([[
        'topics' => [rtStaffTopic($this, $this->master['staff'])],
        'type' => CalendarChanged::TYPE,
        'data' => ['from' => '2026-12-08', 'to' => '2026-12-08'],
    ]]);
});

it('publishes one update to both masters and the whole date range of a reschedule', function () {
    $id = rtCalendarApi($this, 'POST', 'appointments', [
        'client_id' => $this->client,
        'service_id' => $this->service,
        'staff_id' => $this->master['staff'],
        'start' => '2026-12-10T10:00:00+02:00',
    ], headers: ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $this->published->published = [];

    rtCalendarApi($this, 'POST', "appointments/{$id}/reschedule", [
        'start' => '2026-12-08T12:00:00+02:00',
        'staff_id' => $this->owner['staff'],
    ])->assertOk();

    $published = $this->published->summary();

    expect($published)->toHaveCount(1)
        ->and($published[0]['data'])->toBe(['from' => '2026-12-08', 'to' => '2026-12-10'])
        ->and($published[0]['topics'])->toEqualCanonicalizing([
            rtStaffTopic($this, $this->master['staff']),
            rtStaffTopic($this, $this->owner['staff']),
        ]);
});

it('publishes status changes of an appointment too', function () {
    $id = rtCalendarApi($this, 'POST', 'appointments', [
        'client_id' => $this->client,
        'service_id' => $this->service,
        'start' => '2026-12-09T10:00:00+02:00',
    ], token: $this->masterToken, headers: ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');

    rtCalendarApi($this, 'POST', "appointments/{$id}/cancel", ['reason' => 'client_cancelled'], token: $this->masterToken)->assertOk();

    expect($this->published->summary())->toHaveCount(2)
        ->and(array_column($this->published->summary(), 'data'))->toBe([
            ['from' => '2026-12-09', 'to' => '2026-12-09'],
            ['from' => '2026-12-09', 'to' => '2026-12-09'],
        ]);
});

it('publishes schedule changes: exception dates, and an open range for a new weekly template', function () {
    rtCalendarApi($this, 'POST', "staff/{$this->master['staff']}/schedule/exceptions", [
        'date_from' => '2026-12-14',
        'date_to' => '2026-12-15',
        'mode' => 'day_off',
    ], token: $this->masterToken)->assertCreated();

    rtCalendarApi($this, 'PUT', "staff/{$this->owner['staff']}/schedule/templates", [
        'valid_from' => '2026-12-21',
        'intervals' => [['weekday' => 1, 'start' => '10:00', 'end' => '18:00']],
    ])->assertOk();

    expect($this->published->summary())->toBe([
        [
            'topics' => [rtStaffTopic($this, $this->master['staff'])],
            'type' => CalendarChanged::TYPE,
            'data' => ['from' => '2026-12-14', 'to' => '2026-12-15'],
        ],
        [
            'topics' => [rtStaffTopic($this, $this->owner['staff'])],
            'type' => CalendarChanged::TYPE,
            'data' => ['from' => '2026-12-21', 'to' => null],
        ],
    ]);
});

it('publishes nothing when the change is rejected and rolled back', function () {
    rtCalendarApi($this, 'POST', 'appointments', [
        'client_id' => $this->client,
        'service_id' => $this->service,
        'start' => '2026-12-08T07:00:00+02:00',
    ], headers: ['Idempotency-Key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonPath('code', 'outside_hours_confirmation_required');

    rtCalendarApi($this, 'POST', "staff/{$this->owner['staff']}/schedule/exceptions", [
        'date_from' => '2026-12-14',
        'mode' => 'replace',
        'intervals' => [['start' => '18:00', 'end' => '10:00']],
    ])->assertUnprocessable();

    expect($this->published->published)->toBe([]);
});

it('queues the publication as a system job on the notifications queue', function () {
    Queue::fake([PublishRealtimeUpdate::class]);

    rtCalendarApi($this, 'POST', 'appointments', [
        'client_id' => $this->client,
        'service_id' => $this->service,
        'start' => '2026-12-08T10:00:00+02:00',
    ], headers: ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    Queue::assertPushedOn('notifications', PublishRealtimeUpdate::class, fn (PublishRealtimeUpdate $job): bool => $job->update->topics === [rtStaffTopic($this, $this->owner['staff'])]);
    expect((new ReflectionClass(PublishRealtimeUpdate::class))->getAttributes(SystemJob::class))->toHaveCount(1)
        ->and($this->published->published)->toBe([]);
});
