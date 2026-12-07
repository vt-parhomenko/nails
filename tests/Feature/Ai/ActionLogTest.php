<?php

use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Plan\ActionPlan;
use App\Modules\Ai\Plan\PlanItem;
use App\Modules\Booking\Actions\CancelAppointment;
use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\CancelReason;
use App\Modules\Identity\Enums\MembershipRole;
use App\Platform\Audit\ActorKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Finder\Finder;
use Tests\Support\Ai\AgentTurns;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * Журнал дій для застосунку майстра (GET /api/v1/action-log, задача 1.6.6, арх. 8.5.6, 8.18): хто, коли й що
 * зроблено людськими словами, план помічника і чи можна його відкотити з журналу (і чому ні), видимість у студії,
 * фільтри й курсорні сторінки. Кабінет — MasterScenario («зараз» — нд 2026-12-06 10:15, пн–пт 9–18 з обідом 13–14);
 * помічник — заглушка AI (фраза ТЗ «запиши Лену…») і плани вихідного з чернетки ходу без LLM.
 */

beforeEach(function () {
    config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
    Sleep::fake();
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    Http::fake();
    RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Sleep::fake(false);
});

/**
 * @param  array<string, mixed>  $body
 * @param  array<string, string>  $headers
 */
function journalApi(object $test, string $method, string $uri, array $body = [], array $headers = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->s['token'])->withHeaders($headers)->json($method, '/api/v1/'.$uri, $body);
}

/**
 * Сторінка журналу (рядки data).
 *
 * @return list<array<string, mixed>>
 */
function journal(object $test, string $query = '', ?string $token = null): array
{
    return journalApi($test, 'GET', 'action-log'.($query === '' ? '' : '?'.$query), token: $token)->assertOk()->json('data');
}

/**
 * Виконаний план помічника учасника: вихідний на дату — чернетка ходу без LLM, пропозиція й підтвердження через API.
 *
 * @param  array{tenant: string, user: string, staff: string, membership: string}  $member
 */
function journalDayOffPlan(object $test, array $member, string $date, ?string $token = null, MembershipRole $role = MembershipRole::Owner): string
{
    $turn = AgentTurns::create($member);
    $kit = MasterScenario::kit($member, $role, (string) Seed::db()->table('agent_turns')->where('id', $turn)->value('session_id'), $turn);
    $plan = $kit->db->run($member['tenant'], function (Connection $db) use ($kit, $member, $date): ?ActionPlan {
        $kit->plan->add($db, [new PlanItem(null, 0, '', PlanItemType::SetDayOff, ['staff_id' => $member['staff'], 'date' => $date])]);

        return $kit->plan->finalize($db, CarbonImmutable::now());
    }) ?? throw new RuntimeException('The day off plan was not proposed.');

    journalApi($test, 'POST', "agent/plans/{$plan->id}/confirm", ['version' => $plan->version], ['Idempotency-Key' => (string) Str::uuid()], $token)
        ->assertOk()->assertJsonPath('data.status', 'executed');

    return $plan->id;
}

/**
 * Рядки журналу одного плану.
 *
 * @param  list<array<string, mixed>>  $rows
 * @return list<array<string, mixed>>
 */
function journalOfPlan(array $rows, string $planId): array
{
    return array_values(array_filter($rows, fn (array $row): bool => ($row['plan']['id'] ?? null) === $planId));
}

it('tells who did what in human words, newest first, without phones or notes', function () {
    $s = $this->s;
    $staff = $s['owner']['staff'];

    journalApi($this, 'POST', 'clients', ['display_name' => 'Оксана Мельник', 'phone' => '0671234500', 'notes' => 'Алергія на ацетон'])->assertCreated();
    journalApi($this, 'POST', "staff/{$staff}/schedule/exceptions", [
        'date_from' => '2026-12-09', 'mode' => 'replace', 'intervals' => [['start' => '10:00', 'end' => '16:00']],
    ])->assertCreated();
    journalApi($this, 'POST', "appointments/{$s['appointments']['olya']}/cancel", ['reason' => 'client_cancelled'])->assertOk();
    journalApi($this, 'POST', "appointments/{$s['appointments']['marta']}/reschedule", ['start' => '2026-12-10T15:00:00+02:00'])->assertOk();
    // Клієнтка скасувала сама (сторінка керування записом) — та сама дія, актор client_web.
    app(TenantDb::class)->run($s['tenant'], fn (Connection $db) => app(CancelAppointment::class)->handle(
        $db, $s['tenant'], $s['appointments']['iryna'], new AppointmentActor(ActorKind::ClientWeb, $s['clients']['iryna']), CancelReason::ClientCancelled,
    ));
    // Помічник: фраза ТЗ «запиши Лену на пʼятнадцяту» на заглушці → картка → підтвердження (неділя — робоча, арх. 8.5.7).
    $template = Seed::db()->table('schedule_templates')->where('staff_id', $staff)->value('id');
    Seed::db()->table('schedule_template_intervals')->insert(['tenant_id' => $s['tenant'], 'template_id' => $template, 'weekday' => 7, 'start_time' => '09:00', 'end_time' => '18:00', 'kind' => 'work']);
    $turn = journalApi($this, 'POST', 'agent/turns', ['client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => 'запиши Лену на пятнадцяту годину нігті'])
        ->assertStatus(202)->json('data.id');
    $planId = journalApi($this, 'GET', "agent/turns/{$turn}")->json('data.plan_id');
    $plan = journalApi($this, 'GET', "agent/plans/{$planId}")->json('data');
    journalApi($this, 'POST', "agent/plans/{$planId}/confirm", ['version' => $plan['version']], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();

    $response = journalApi($this, 'GET', 'action-log')->assertOk();
    $rows = $response->json('data');

    expect(array_map(fn (array $r): array => [$r['operation'], $r['actor']['label'], $r['title']], $rows))->toBe([
        ['appointment.create', 'Помічник', 'Новий запис'],
        ['appointment.cancel', 'Клієнтка на сторінці запису', 'Запис скасовано'],
        ['appointment.reschedule', 'Ви', 'Запис перенесено'],
        ['appointment.cancel', 'Ви', 'Запис скасовано'],
        ['schedule_exception.create', 'Ви', 'Інші робочі години'],
        ['client.create', 'Ви', 'Нова клієнтка'],
    ])
        ->and(array_column($rows, 'details'))->toBe([
            'Олена П., нд, 6 грудня, 15:00 · Корекція нарощування',
            'Ірина С., пн, 7 грудня, 12:00',
            'Марта К., вт, 8 грудня, 15:00 → чт, 10 грудня, 15:00',
            'Оля М., вт, 8 грудня, 11:00',
            'ср, 9 грудня, 10:00–16:00',
            'Оксана М.',
        ])
        ->and($rows[0])->toMatchArray([
            'actor' => ['type' => 'master_agent', 'label' => 'Помічник', 'is_assistant' => true, 'is_me' => true, 'staff_id' => $staff],
            'entity' => ['type' => 'appointment', 'id' => appointmentAtLocal($s, '2026-12-06 15:00')],
            'reversible' => true,
        ])
        ->and($rows[0]['plan'])->toMatchArray([
            'id' => $planId,
            'title' => 'Новий запис: нд, 6 грудня, 15:00',
            'origin' => 'master_agent',
            'status' => 'executed',
            'undoes_plan_id' => null,
            'reverted_by_plan_id' => null,
            'undo' => ['available' => true, 'reason' => null, 'message' => null, 'until' => '2026-12-07T10:15:00+02:00'],
        ])
        ->and($rows[1]['actor'])->toBe(['type' => 'client_web', 'label' => 'Клієнтка на сторінці запису', 'is_assistant' => false, 'is_me' => false, 'staff_id' => null])
        ->and(array_column(array_slice($rows, 1), 'plan'))->toBe([null, null, null, null, null])
        ->and(CarbonImmutable::parse($rows[0]['occurred_at'])->getOffset())->toBe(7200)
        ->and($response->json('meta.next_cursor'))->toBeNull();

    // Ні телефонів, ні нотаток, ні стану до й після зміни.
    $text = (string) json_encode($response->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    expect($text)->toContain('Оксана М.')->not->toContain('Мельник')->not->toContain('671234500')->not->toContain('Алергія')
        ->not->toContain('+38067')->not->toContain('"before"')->not->toContain('"after"');
});

it('offers «Відкотити» only for the last own plan within 24 hours and the undo from the log works', function () {
    $owner = $this->s['owner'];
    $first = journalDayOffPlan($this, $owner, '2026-12-09');
    $second = journalDayOffPlan($this, $owner, '2026-12-10');

    $rows = journal($this);
    expect(array_map(fn (array $r): array => [$r['operation'], $r['title'], $r['details'], $r['reversible']], $rows))->toBe([
        ['schedule_exception.create', 'Вихідний', 'чт, 10 грудня', true],
        ['schedule_exception.create', 'Вихідний', 'ср, 9 грудня', true],
    ])
        ->and($rows[0]['plan']['id'])->toBe($second)
        ->and($rows[0]['plan']['undo'])->toBe(['available' => true, 'reason' => null, 'message' => null, 'until' => '2026-12-07T10:15:00+02:00'])
        ->and($rows[1]['plan']['undo'])->toBe(['available' => false, 'reason' => 'not_last', 'message' => 'Відкотити можна лише останню дію помічника.', 'until' => null]);

    // «Відкотити» в журналі — той самий POST /agent/plans/{id}/undo для plan.id рядка.
    $undo = journalApi($this, 'POST', "agent/plans/{$rows[0]['plan']['id']}/undo")->assertOk()->json('data.id');

    $rows = journal($this);
    expect(array_map(fn (array $r): array => [$r['operation'], $r['actor']['label'], $r['title'], $r['details'], $r['reversible']], $rows))->toBe([
        ['schedule_exception.delete', 'Помічник', 'Вихідний скасовано', 'чт, 10 грудня', false],
        ['schedule_exception.create', 'Помічник', 'Вихідний', 'чт, 10 грудня', true],
        ['schedule_exception.create', 'Помічник', 'Вихідний', 'ср, 9 грудня', true],
    ])
        ->and($rows[0]['plan'])->toMatchArray(['id' => $undo, 'title' => 'Повернути як було', 'origin' => 'undo', 'status' => 'executed', 'undoes_plan_id' => $second])
        ->and($rows[0]['plan']['undo'])->toMatchArray(['available' => false, 'reason' => 'undo_of_undo'])
        ->and($rows[1]['plan'])->toMatchArray(['status' => 'reverted', 'reverted_by_plan_id' => $undo])
        ->and($rows[1]['plan']['undo'])->toMatchArray(['available' => false, 'reason' => 'already_reverted', 'message' => 'Уже відкочено.'])
        ->and($rows[2]['plan']['undo']['reason'])->toBe('not_last');

    // Минуло понад 24 год.
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addHours(25));
    expect(journalOfPlan(journal($this), $first)[0]['plan']['undo'])
        ->toBe(['available' => false, 'reason' => 'expired', 'message' => 'Минуло понад 24 год — відкотити вже не можна.', 'until' => null]);
});

it('shows a studio master only her own actions and the owner everything, with «Відкотити» only for own plans', function () {
    $this->s = MasterScenario::create('studio');
    $s = $this->s;
    $master = MasterScenario::studioMaster($s['tenant']);
    $masterToken = MasterApi::token($master['user'], $s['tenant']);

    journalApi($this, 'POST', 'clients', ['display_name' => 'Оксана Мельник'])->assertCreated();
    $ownerPlan = journalDayOffPlan($this, $s['owner'], '2026-12-09');
    journalApi($this, 'POST', 'clients', ['display_name' => 'Тетяна Бойко'], token: $masterToken)->assertCreated();
    $masterPlan = journalDayOffPlan($this, $master, '2026-12-10', $masterToken, MembershipRole::Master);

    $mine = journal($this, token: $masterToken);
    expect(array_map(fn (array $r): array => [$r['actor']['label'], $r['title'], $r['details'], $r['actor']['is_me']], $mine))->toBe([
        ['Помічник', 'Вихідний', 'чт, 10 грудня', true],
        ['Ви', 'Нова клієнтка', 'Тетяна Б.', true],
    ])
        ->and($mine[0]['plan']['undo']['available'])->toBeTrue();

    $all = journal($this);
    expect(array_map(fn (array $r): array => [$r['actor']['label'], $r['title'], $r['details'], $r['actor']['is_me'], $r['actor']['staff_id']], $all))->toBe([
        ['Помічник · Марія', 'Вихідний', 'чт, 10 грудня · Марія', false, $master['staff']],
        ['Марія', 'Нова клієнтка', 'Тетяна Б.', false, $master['staff']],
        ['Помічник', 'Вихідний', 'ср, 9 грудня', true, $s['owner']['staff']],
        ['Ви', 'Нова клієнтка', 'Оксана М.', true, $s['owner']['staff']],
    ])
        ->and($all[0]['plan']['undo'])->toBe(['available' => false, 'reason' => 'not_yours', 'message' => 'Відкотити може лише той, хто давав команду помічнику.', 'until' => null])
        ->and($all[2]['plan']['undo']['available'])->toBeTrue();

    // Фільтри: майстер, план, хто зробив.
    expect(array_column(journal($this, "staff={$master['staff']}"), 'details'))->toBe(['чт, 10 грудня · Марія', 'Тетяна Б.'])
        ->and(array_column(journal($this, "plan={$masterPlan}"), 'operation'))->toBe(['schedule_exception.create'])
        ->and(array_column(journal($this, 'actor[]=assistant'), 'title'))->toBe(['Вихідний', 'Вихідний'])
        ->and(array_column(journal($this, 'actor[]=staff&actor[]=client'), 'title'))->toBe(['Нова клієнтка', 'Нова клієнтка'])
        ->and(journal($this, 'actor[]=system'))->toBe([])
        ->and(array_column(journal($this, "staff={$master['staff']}", $masterToken), 'title'))->toBe(['Вихідний', 'Нова клієнтка']);

    journalApi($this, 'GET', "action-log?staff={$s['owner']['staff']}", token: $masterToken)->assertForbidden();
    journalApi($this, 'GET', 'action-log?staff='.Str::uuid7())->assertUnprocessable()->assertJsonValidationErrors(['staff']);
    journalApi($this, 'GET', "action-log?plan={$ownerPlan}", token: $masterToken)->assertUnprocessable()->assertJsonValidationErrors(['plan']);
    journalApi($this, 'GET', 'action-log?plan='.Str::uuid7())->assertUnprocessable()->assertJsonValidationErrors(['plan']);
    journalApi($this, 'GET', 'action-log?actor[]=robot')->assertUnprocessable()->assertJsonValidationErrors(['actor.0']);
    journalApi($this, 'POST', "agent/plans/{$masterPlan}/undo")->assertNotFound();
});

it('pages with a cursor without gaps or repeats and refuses a forged cursor', function () {
    foreach (range(1, 5) as $n) {
        journalApi($this, 'POST', 'clients', ['display_name' => "Клієнтка {$n}"])->assertCreated();
    }

    $all = array_column(journal($this, 'per_page=100'), 'id');
    $seen = [];
    $cursor = null;
    $pages = 0;

    do {
        $response = journalApi($this, 'GET', 'action-log?'.http_build_query(array_filter(['per_page' => 2, 'cursor' => $cursor])))->assertOk();
        $seen = [...$seen, ...array_column($response->json('data'), 'id')];
        $cursor = $response->json('meta.next_cursor');
        $pages++;
    } while ($cursor !== null && $pages < 10);

    $forged = rtrim(strtr(base64_encode((string) json_encode(['id' => "x' or 1=1 --", '_pointsToNextItems' => true])), '+/', '-_'), '=');

    expect($all)->toHaveCount(5)
        ->and($seen)->toBe($all)
        ->and($pages)->toBe(3);
    journalApi($this, 'GET', "action-log?cursor={$forged}")->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
    journalApi($this, 'GET', 'action-log?cursor=garbage')->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
});

it('has a title for every operation the code writes to the action log', function () {
    $operations = [];

    // ActionLog::record(..., operation: …) — рядок з operation: (зокрема тернарні 'tenant.suspend' : 'tenant.resume');
    // записи — позиційним аргументом 'appointment.*' (StatusTransition, AppointmentSideEffects).
    foreach (Finder::create()->files()->name('*.php')->in(app_path('Modules'))->path('Actions') as $file) {
        foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) ?: [] as $line) {
            $pattern = str_contains($line, 'operation:') ? "/'([a-z_]+\.[a-z_]+)'/" : "/'(appointment\.[a-z_]+)'/";
            preg_match_all($pattern, $line, $matches);
            array_push($operations, ...$matches[1]);
        }
    }

    $operations = array_values(array_unique($operations));
    sort($operations);

    expect($operations)->toContain('appointment.cancel', 'appointment.restore', 'schedule_exception.create', 'client.erase', 'tenant.suspend', 'landing.photo_remove')
        ->and(array_values(array_filter($operations, fn (string $op): bool => ! Lang::has("action_log.op.{$op}"))))->toBe([]);
});

function appointmentAtLocal(array $s, string $local): ?string
{
    $id = Seed::db()->table('appointments')->where('tenant_id', $s['tenant'])
        ->where('starts_at', CarbonImmutable::parse($local, MasterScenario::TZ)->toIso8601String())
        ->whereIn('status', ['pending', 'confirmed'])->value('id');

    return is_string($id) ? $id : null;
}
