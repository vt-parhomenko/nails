<?php

use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\PlanItem;
use App\Platform\Http\Middleware\EnsureIdempotency;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Ai\AgentTurns;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Api\MasterApi;
use Tests\Support\Api\PublicApi;
use Tests\Support\Concurrency\ParallelRequests;
use Tests\Support\Schema\Seed;

/*
 * Підтвердження плану конкурує з клієнтським записом на дату, яку план закриває (задача 1.5.6, арх. 6.5, 8.5.4):
 * PlanExecutor бере ті самі advisory-lock у тому самому порядку (ексклюзивний lock розкладу майстра, далі майстер-день)
 * до повторної перевірки. Тож або клієнт отримує 409 і день закрито, або майстер — 409 plan_stale з оновленою карткою,
 * де вже видно новий запис; але ніколи «вихідний» і тихий запис водночас. Запити — окремі процеси PHP у реальному
 * часі; дата — найближчий вівторок щонайменше за два дні від сьогодні.
 */

beforeEach(function () {
    $this->a = PublicApi::tenant();
    $this->owner = MasterApi::member('owner', tenantId: $this->a['tenant'], name: 'Власниця');
    $this->token = MasterApi::token($this->owner['user'], $this->a['tenant']);
    $this->day = CarbonImmutable::now(PublicApi::TZ)->addDays(2)->next(CarbonImmutable::TUESDAY)->toDateString();
});

it('lets either the day off or the client booking win, and the loser sees why', function () {
    $turn = AgentTurns::create($this->owner, ['status' => 'running']);
    $kit = MasterScenario::kit($this->owner, session: (string) Seed::db()->table('agent_turns')->where('id', $turn)->value('session_id'), turn: $turn);
    $plan = $kit->db->run($this->a['tenant'], function (Connection $db) use ($kit) {
        $kit->plan->add($db, [new PlanItem(null, 0, '', PlanItemType::SetDayOff, ['staff_id' => $this->a['staff'], 'date' => $this->day])]);

        return $kit->plan->finalize($db, CarbonImmutable::now());
    });
    $dayKey = "{$this->a['tenant']}:{$this->a['staff']}:{$this->day}";
    DB::connection('pgsql_migrator')->select('select pg_advisory_lock(hashtextextended(?, 0))', [$dayKey]);

    try {
        [$confirm, $booking] = ParallelRequests::run([
            [
                'method' => 'POST',
                'uri' => "/api/v1/agent/plans/{$plan->id}/confirm",
                'headers' => ['Authorization' => "Bearer {$this->token}", EnsureIdempotency::HEADER => PublicApi::key()],
                'body' => ['version' => $plan->version],
            ],
            [
                'method' => 'POST',
                'uri' => "/api/public/v1/{$this->a['slug']}/bookings",
                'headers' => [EnsureIdempotency::HEADER => PublicApi::key()],
                'body' => PublicApi::booking($this->a, "{$this->day} 10:00"),
            ],
        ], function () use ($dayKey) {
            // Обидва запити стали в чергу на lock-и (майстер-день чи розклад) — відпускаємо: далі вирішує порядок lock-ів.
            ParallelRequests::waitForLockWaiters(2);
            DB::connection('pgsql_migrator')->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$dayKey]);
        });
    } finally {
        DB::connection('pgsql_migrator')->select('select pg_advisory_unlock_all()');
    }

    $booked = Seed::db()->table('appointments')->where('tenant_id', $this->a['tenant'])->whereIn('status', ['pending', 'confirmed'])->count();
    $closed = Seed::db()->table('schedule_exceptions')->where('tenant_id', $this->a['tenant'])->where('date_from', $this->day)->where('mode', 'day_off')->count();

    expect([$confirm['status'], $booking['status']])->toBeIn([[200, 409], [409, 201]]);

    if ($confirm['status'] === 200) {
        expect($booking['body']['code'])->toBeIn(['slot_taken', 'slot_not_offered'])
            ->and($booked)->toBe(0)
            ->and($closed)->toBe(1);
    } else {
        $warnings = collect($confirm['body']['card']['items'][0]['blocks'])->where('type', 'warning')->pluck('text')->implode(' ');

        expect($confirm['body']['code'])->toBe('plan_stale')
            ->and($warnings)->toContain('1 запис лишається')
            ->and($booked)->toBe(1)
            ->and($closed)->toBe(0)
            ->and((int) Seed::db()->table('action_plans')->where('id', $plan->id)->value('version'))->toBe(2);
    }
});
