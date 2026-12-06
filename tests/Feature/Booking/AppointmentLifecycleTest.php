<?php

use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Actions\RescheduleAppointment;
use App\Modules\Booking\Actions\RestoreAppointment;
use App\Modules\Booking\Actions\UpdateAppointment;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Data\AppointmentChanges;
use App\Modules\Booking\Data\AppointmentReschedule;
use App\Modules\Booking\Data\SlotOption;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Booking\Enums\RestoreRejection;
use App\Modules\Booking\Events\AppointmentPendingOverdue;
use App\Modules\Booking\Exceptions\RestoreRejected;
use App\Modules\Booking\Exceptions\SlotUnavailable;
use App\Modules\Booking\Exceptions\TimeNotOffered;
use App\Modules\Scheduling\Enums\Audience;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Життєвий цикл запису на рівні Actions (задача 1.2.5; арх. 4.6, 6.2, 6.5, 8.5.6, 9.5):
 * - RestoreAppointment — єдиний шлях із cancelled (≤ 24 год, незмінна version, EXCLUDE);
 * - перенесення клієнтом (CLIENT) — повторна перевірка вікон з exclude_appointment_id (кейси арх. 6.6);
 * - appointments:autocomplete — завершення через 12 год після кінця й нагадування про pending понад 2 год.
 *
 * Майстриня Олена: пн–пт 09:00–18:00, послуга 60 хв; «зараз» — понеділок 07.12.2026 08:00 за Києвом.
 */

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 06:00:00', 'UTC'));
    $this->owner = MasterApi::member();
    $this->tenant = $this->owner['tenant'];
    $this->staff = $this->owner['staff'];
    Seed::bookingRules($this->tenant, ['compaction_enabled' => true, 'compaction_slots' => 3]);
    Seed::weeklyTemplate($this->tenant, $this->staff, '2026-12-01', null, array_map(fn (int $d) => [$d, '09:00', '18:00', 'work'], [1, 2, 3, 4, 5]));
    $this->service = Seed::service($this->tenant);
    $this->client = Seed::client($this->tenant, '+380671112233');
    $this->actor = new AppointmentActor(ActorKind::Staff, $this->staff, $this->owner['user']);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * @param  array<string, mixed>  $attributes
 */
function lifeSeed(object $test, string $localStart, string $status = 'confirmed', array $attributes = []): string
{
    $start = CarbonImmutable::parse($localStart, 'Europe/Kyiv');
    $row = Seed::appointment($test->tenant, $test->staff, $test->client, $start->toIso8601String(), $start->addHour()->toIso8601String(),
        array_merge(['status' => $status, 'total_price_amount' => 50000], $attributes));
    Seed::db()->table('appointments')->insert($row);
    Seed::appointmentItem($test->tenant, $row['id'], $test->service);

    return $row['id'];
}

/**
 * Дія в транзакції тенанта під nails_app (RLS), як у запиті чи задачі.
 */
function lifeRun(object $test, Closure $fn): mixed
{
    return app(TenantDb::class)->run($test->tenant, fn (Connection $db): mixed => $fn($db));
}

function lifeCancel(object $test, string $id): string
{
    lifeRun($test, fn (Connection $db) => app(CancelAppointment::class)->handle($db, $test->tenant, $id, $test->actor, CancelReason::Undo));

    return (string) Seed::db()->table('action_log')->where('entity_id', $id)->where('operation', 'appointment.cancel')->value('id');
}

function lifeRestore(object $test, string $id, string $logId): AppointmentStatus
{
    return lifeRun($test, fn (Connection $db) => app(RestoreAppointment::class)->handle($db, $test->tenant, $id, $logId, new AppointmentActor(ActorKind::MasterAgent, $test->staff, $test->owner['user'])));
}

function lifeRejection(Closure $fn): ?RestoreRejection
{
    try {
        $fn();
    } catch (RestoreRejected $e) {
        return $e->reason;
    }

    return null;
}

/**
 * @param  list<SlotOption>  $options
 * @return list<string> локальні 'Y-m-d H:i' альтернатив
 */
function lifeTimes(array $options): array
{
    return array_map(fn (SlotOption $o): string => $o->start->setTimezone('Europe/Kyiv')->format('Y-m-d H:i'), $options);
}

describe('RestoreAppointment', function () {
    it('returns a cancelled appointment to its previous status and clears the cancellation', function (string $previous) {
        $id = lifeSeed($this, '2026-12-08 10:00', $previous);
        $logId = lifeCancel($this, $id);

        expect(lifeRestore($this, $id, $logId))->toBe(AppointmentStatus::from($previous));

        $row = Seed::db()->table('appointments')->where('id', $id)->sole();
        $log = Seed::db()->table('action_log')->where('entity_id', $id)->where('operation', 'appointment.restore')->sole();

        expect($row)->toMatchObject(['status' => $previous, 'cancelled_at' => null, 'cancelled_by' => null, 'cancel_reason' => null, 'version' => 3])
            ->and($log)->toMatchObject(['actor_type' => 'master_agent', 'version_after' => 3])
            ->and(json_decode((string) $log->before, true))->toEqual(['status' => 'cancelled', 'cancelled_by' => 'staff', 'cancel_reason' => 'undo'])
            ->and(json_decode((string) $log->after, true))->toEqual(['status' => $previous, 'cancelled_by' => null, 'cancel_reason' => null, 'undoes_log_id' => $logId])
            ->and(Seed::db()->table('appointment_events')->where('appointment_id', $id)->pluck('event')->all())->toBe(['cancelled', 'restored'])
            ->and((int) Seed::db()->table('tenants')->where('id', $this->tenant)->value('calendar_version'))->toBe(2);
    })->with(['pending', 'confirmed']);

    it('refuses after 24 hours, after any later change, on a taken slot and without the cancellation entry', function () {
        $expired = lifeSeed($this, '2026-12-08 10:00');
        $expiredLog = lifeCancel($this, $expired);
        Seed::db()->table('action_log')->where('id', $expiredLog)->update(['occurred_at' => now()->subHours(25)]);

        $changed = lifeSeed($this, '2026-12-08 12:00');
        $changedLog = lifeCancel($this, $changed);
        lifeRun($this, fn (Connection $db) => app(UpdateAppointment::class)->handle($db, $this->tenant, $changed, 2, new AppointmentChanges(staffNoteSet: true, staffNote: 'Передзвонити'), $this->actor));

        $taken = lifeSeed($this, '2026-12-08 14:00');
        $takenLog = lifeCancel($this, $taken);
        lifeSeed($this, '2026-12-08 14:30');

        $fakeLog = (string) Str::uuid7();
        Seed::db()->table('action_log')->insert([
            'id' => $fakeLog,
            'tenant_id' => $this->tenant,
            'actor_type' => 'staff',
            'entity_type' => 'appointment',
            'entity_id' => $changed,
            'operation' => 'appointment.create',
            'after' => json_encode(['status' => 'confirmed']),
            'version_after' => 1,
        ]);

        expect(lifeRejection(fn () => lifeRestore($this, $expired, $expiredLog)))->toBe(RestoreRejection::Expired)
            ->and(lifeRejection(fn () => lifeRestore($this, $changed, $changedLog)))->toBe(RestoreRejection::Changed)
            ->and(lifeRejection(fn () => lifeRestore($this, $taken, $takenLog)))->toBe(RestoreRejection::SlotTaken)
            ->and(lifeRejection(fn () => lifeRestore($this, $changed, $fakeLog)))->toBe(RestoreRejection::NotACancellation)
            ->and(lifeRejection(fn () => lifeRestore($this, $taken, $changedLog)))->toBe(RestoreRejection::NotACancellation)
            ->and(Seed::db()->table('appointments')->whereIn('id', [$expired, $changed, $taken])->pluck('status')->unique()->all())->toBe(['cancelled']);

        // Уже повернутий запис удруге не повертається: версія змінилася.
        $once = lifeSeed($this, '2026-12-09 10:00');
        $onceLog = lifeCancel($this, $once);
        lifeRestore($this, $once, $onceLog);

        expect(lifeRejection(fn () => lifeRestore($this, $once, $onceLog)))->toBe(RestoreRejection::Changed);
    });
});

describe('RescheduleAppointment by a client', function () {
    it('checks the new time among the client windows counted without the own appointment (arch. 6.6)', function () {
        // Свій запис 12:00 + чужий 09:00: без виключення клієнт бачив би 10:00, 11:00, 13:00.
        $own = lifeSeed($this, '2026-12-08 12:00', attributes: ['source' => 'web']);
        lifeSeed($this, '2026-12-08 09:00');
        $reschedule = fn (string $local) => lifeRun($this, fn (Connection $db) => app(RescheduleAppointment::class)->handle($db, $this->tenant, $own,
            new AppointmentReschedule(CarbonImmutable::parse($local, 'Europe/Kyiv'), Audience::Client), new AppointmentActor(ActorKind::ClientWeb, $this->client)));

        try {
            $reschedule('2026-12-08 13:00');
            $this->fail('13:00 must be refused: the client windows are 10:00, 11:00 and 12:00.');
        } catch (TimeNotOffered $e) {
            // 13:00 вільне, але не пропонується (ущільнення): не «щойно зайняли».
            expect(lifeTimes($e->alternatives))->toBe(['2026-12-08 10:00', '2026-12-08 11:00', '2026-12-08 12:00']);
        }

        try {
            $reschedule('2026-12-08 09:30');
            $this->fail('09:30 overlaps the other appointment at 09:00.');
        } catch (SlotUnavailable $e) {
            expect(lifeTimes($e->alternatives))->toBe(['2026-12-08 10:00', '2026-12-08 11:00', '2026-12-08 12:00']);
        }

        $reschedule('2026-12-08 10:00');

        expect(Seed::db()->table('appointments')->where('id', $own)->sole())->toMatchObject(['status' => 'confirmed', 'version' => 2])
            ->and(Seed::db()->table('action_log')->where('entity_id', $own)->value('actor_type'))->toBe('client_web');
    });

    it('treats the day with only the own appointment as empty and re-applies the confirmation mode', function () {
        $own = lifeSeed($this, '2026-12-08 12:00', attributes: ['source' => 'web']);
        Seed::db()->table('booking_rules')->where('tenant_id', $this->tenant)->update(['confirmation_mode' => 'manual']);
        Seed::db()->table('tenants')->where('id', $this->tenant)->increment('calendar_version');

        lifeRun($this, fn (Connection $db) => app(RescheduleAppointment::class)->handle($db, $this->tenant, $own,
            new AppointmentReschedule(CarbonImmutable::parse('2026-12-08 09:00', 'Europe/Kyiv'), Audience::Client), new AppointmentActor(ActorKind::ClientWeb, $this->client)));

        expect(Seed::db()->table('appointments')->where('id', $own)->sole())->toMatchObject(['status' => 'pending', 'confirmed_at' => null]);
    });
});

describe('appointments:autocomplete', function () {
    it('completes confirmed appointments 12 hours after their end, in every tenant', function () {
        CarbonImmutable::setTestNow();
        $other = MasterApi::member();
        $otherClient = Seed::client($other['tenant']);
        $now = CarbonImmutable::now();
        // Записи по 1 хв: межа «12 год після кінця» перевіряється з обох боків, а записи не перетинаються.
        $seed = function (string $tenant, string $staff, string $client, CarbonImmutable $end, string $status = 'confirmed'): string {
            $row = Seed::appointment($tenant, $staff, $client, $end->subMinute()->toIso8601String(), $end->toIso8601String(), ['status' => $status, 'total_price_amount' => 70000]);
            Seed::db()->table('appointments')->insert($row);

            return $row['id'];
        };

        $due = $seed($this->tenant, $this->staff, $this->client, $now->subHours(12)->subMinute());
        // Той самий пакет тенанта: інший майстер і інша дата — lock-и пакета беруться одразу на всіх.
        $second = MasterApi::member('master', tenantId: $this->tenant, name: 'Марія');
        $dueSecond = $seed($this->tenant, $second['staff'], $this->client, $now->subHours(40));
        $dueOther = $seed($other['tenant'], $other['staff'], $otherClient, $now->subHours(30));
        $recent = $seed($this->tenant, $this->staff, $this->client, $now->subHours(12)->addMinute());
        $pending = $seed($this->tenant, $this->staff, $this->client, $now->subHours(20), 'pending');

        $this->artisan('appointments:autocomplete')->assertSuccessful();

        $statuses = Seed::db()->table('appointments')->pluck('status', 'id')->all();
        $event = Seed::db()->table('appointment_events')->where('appointment_id', $due)->where('event', 'completed')->sole();

        expect($statuses[$due])->toBe('completed')
            ->and($statuses[$dueSecond])->toBe('completed')
            ->and($statuses[$dueOther])->toBe('completed')
            ->and($statuses[$recent])->toBe('confirmed')
            ->and($statuses[$pending])->toBe('pending')
            ->and(Seed::db()->table('appointments')->where('id', $due)->value('final_price_amount'))->toBe(70000)
            ->and($event)->toMatchObject(['actor_type' => 'system', 'actor_id' => null])
            ->and(json_decode((string) $event->data, true))->toEqual(['from' => 'confirmed', 'to' => 'completed', 'automatic' => true])
            ->and(Seed::db()->table('action_log')->where('entity_id', $due)->sole())->toMatchObject(['operation' => 'appointment.complete', 'actor_type' => 'system']);

        // Повторний запуск нічого не змінює.
        $this->artisan('appointments:autocomplete')->assertSuccessful();
        expect(Seed::db()->table('action_log')->where('entity_id', $due)->count())->toBe(1);
    });

    it('reminds once about appointments pending for more than 2 hours, without declining them', function () {
        CarbonImmutable::setTestNow();
        Event::fake([AppointmentPendingOverdue::class]);
        $now = CarbonImmutable::now();
        $seed = function (CarbonImmutable $createdAt, int $inHours) use ($now): string {
            $start = $now->addHours($inHours);
            $row = Seed::appointment($this->tenant, $this->staff, $this->client, $start->toIso8601String(), $start->addHour()->toIso8601String(),
                ['status' => 'pending', 'created_at' => $createdAt->toIso8601String()]);
            Seed::db()->table('appointments')->insert($row);

            return $row['id'];
        };

        $old = $seed($now->subHours(3), 24);
        $fresh = $seed($now->subMinutes(90), 26);

        $this->artisan('appointments:autocomplete')->assertSuccessful();
        $this->artisan('appointments:autocomplete')->assertSuccessful();

        expect(Seed::db()->table('appointment_events')->where('event', 'pending_overdue')->pluck('appointment_id')->all())->toBe([$old])
            ->and(Seed::db()->table('appointments')->where('id', $old)->sole())->toMatchObject(['status' => 'pending', 'version' => 1]);

        Event::assertDispatchedTimes(AppointmentPendingOverdue::class, 1);
        Event::assertDispatched(AppointmentPendingOverdue::class, fn (AppointmentPendingOverdue $e): bool => $e->appointmentId === $old && $e->staffId === $this->staff);
        expect(Seed::db()->table('appointments')->where('id', $fresh)->value('status'))->toBe('pending');
    });
});
