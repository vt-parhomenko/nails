<?php

use App\Modules\Ai\Agent\Tools\DraftBroadcastTool;
use App\Modules\Ai\Agent\Tools\MasterTool;
use App\Modules\Ai\Agent\Tools\ProposeBookingTool;
use App\Modules\Ai\Agent\Tools\ProposeBulkCancelTool;
use App\Modules\Ai\Agent\Tools\ProposeCancelTool;
use App\Modules\Ai\Agent\Tools\ProposeDayOffTool;
use App\Modules\Ai\Agent\Tools\ProposeScheduleOverrideTool;
use App\Modules\Ai\Agent\Tools\RemovePlanItemTool;
use App\Modules\Ai\Agent\Tools\ToolKit;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Identity\Enums\MembershipRole;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\Ai\AgentTurns;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * Інструменти пропозицій агента майстра (задача 1.5.6, арх. 8.5.3) без LLM — що бачить модель і з якими помилками може
 * виправитися — і хід зі справжнім шлюзом на фейковому транспорті OpenRouter: ескалація після двох невалідних
 * propose_* поспіль (арх. 8.4), уточнювальне питання (turn.clarification).
 */

beforeEach(function () {
    Sleep::fake();
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    $this->events = RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
    $this->turn = AgentTurns::create($this->s['owner'], ['status' => 'running']);
    $session = (string) Seed::db()->table('agent_turns')->where('id', $this->turn)->value('session_id');
    $this->kit = MasterScenario::kit($this->s['owner'], session: $session, turn: $this->turn);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Sleep::fake(false);
});

/**
 * @param  class-string<MasterTool>  $class
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function propose(ToolKit $kit, string $class, array $arguments): array
{
    return app()->make($class, ['kit' => $kit])->handle($arguments);
}

function issueRef(ToolKit $kit, AgentRefType $type, string $id): string
{
    return $kit->db->run($kit->ctx->tenantId(), fn ($db) => $kit->ctx->refs->ref($db, $type, $id));
}

describe('proposals', function () {
    it('only drafts a plan: the item gets a dry run and nothing changes', function () {
        $a = issueRef($this->kit, AgentRefType::Appointment, $this->s['appointments']['iryna']);
        $result = propose($this->kit, ProposeCancelTool::class, ['appointment_ref' => $a, 'reason' => 'client_cancelled']);
        $plan = DB::connection('pgsql_migrator')->table('action_plans')->where('turn_id', $this->turn)->sole();

        expect($result)->toMatchArray(['ok' => true, 'item_seqs' => [1], 'status' => 'ok'])
            ->and($result['items'][0]['summary_uk'])->toBe('Скасувати запис: Ірина С., пн, 7 грудня, 12:00')
            ->and($result['note_uk'])->toContain('Не кажи «зроблено»')
            ->and($plan->status)->toBe('draft')
            ->and(Seed::db()->table('appointments')->where('id', $this->s['appointments']['iryna'])->value('status'))->toBe('confirmed')
            ->and(Seed::db()->table('action_log')->where('tenant_id', $this->s['tenant'])->count())->toBe(0);
    });

    it('answers errors the model can recover from and counts the invalid proposals in a row', function () {
        $c = issueRef($this->kit, AgentRefType::Client, $this->s['clients']['olena_p']);
        $s = issueRef($this->kit, AgentRefType::Service, $this->s['services']['gel']);
        $a = issueRef($this->kit, AgentRefType::Appointment, $this->s['appointments']['iryna']);

        expect(propose($this->kit, ProposeBookingTool::class, ['client' => ['ref' => 'c99'], 'date' => '2026-12-08', 'time' => '10:00', 'service_refs' => [$s]]))
            ->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
            ->and($this->kit->plan->shouldEscalate())->toBeFalse()
            ->and(propose($this->kit, ProposeBookingTool::class, ['client' => ['ref' => $c], 'date' => '2026-12-08', 'time' => '25:00', 'service_refs' => [$s]]))
            ->toMatchArray(['ok' => false, 'error' => 'invalid_time'])
            ->and($this->kit->plan->shouldEscalate())->toBeTrue()
            ->and(propose($this->kit, DraftBroadcastTool::class, [
                'recipients' => ['appointment_refs' => [$a]], 'purpose' => 'custom', 'text' => 'Привіт, {ім\'я}! Деталі на https://evil.example.com',
            ]))->toMatchArray(['ok' => false, 'error' => 'foreign_link'])
            ->and(propose($this->kit, DraftBroadcastTool::class, [
                'recipients' => ['appointment_refs' => [$a]], 'purpose' => 'custom', 'text' => 'Привіт, {прізвище}!',
            ]))->toMatchArray(['ok' => false, 'error' => 'unknown_placeholder'])
            ->and(propose($this->kit, ProposeBulkCancelTool::class, ['date_from' => '2026-12-09', 'reason' => 'master_unavailable']))
            ->toMatchArray(['ok' => false, 'error' => 'not_found'])
            // Валідна пропозиція скидає лічильник.
            ->and(propose($this->kit, ProposeBookingTool::class, ['client' => ['ref' => $c], 'date' => '2026-12-08', 'time' => '15:30', 'service_refs' => [$s]]))
            ->toMatchArray(['ok' => true, 'status' => 'conflict'])
            ->and($this->kit->plan->shouldEscalate())->toBeFalse();
    });

    it('skips days that are already off, keeps the template breaks and removes an item by seq', function () {
        $result = propose($this->kit, ProposeScheduleOverrideTool::class, ['days' => [
            ['date' => '2026-12-12', 'day_off' => true],
            ['date' => '2026-12-09', 'intervals' => [['start' => '10:00', 'end' => '18:00']]],
            ['date' => '2026-12-10', 'intervals' => [['start' => '10:00', 'end' => '12:00']]],
        ]]);
        $items = DB::connection('pgsql_migrator')->table('action_items')->orderBy('seq')->get();

        expect($result['item_seqs'])->toBe([1, 2])
            ->and(json_decode($items[0]->params, true))->toMatchArray(['date' => '2026-12-09', 'breaks' => [['start' => '13:00', 'end' => '14:00']]])
            ->and(json_decode($items[1]->params, true)['breaks'])->toBe([])
            ->and(propose($this->kit, ProposeDayOffTool::class, ['date_from' => '2026-12-12', 'date_to' => '2026-12-13']))
            ->toMatchArray(['ok' => false, 'error' => 'nothing_to_propose'])
            ->and(propose($this->kit, RemovePlanItemTool::class, ['seq' => 2]))->toMatchArray(['ok' => true, 'removed_seq' => 2])
            ->and(propose($this->kit, RemovePlanItemTool::class, ['seq' => 7]))->toMatchArray(['ok' => false, 'error' => 'unknown_item']);
    });

    it('lets a studio master propose only for herself', function () {
        $this->s = MasterScenario::create('studio');
        $master = MasterScenario::studioMaster($this->s['tenant']);
        $turn = AgentTurns::create($master, ['status' => 'running']);
        $kit = MasterScenario::kit($master, MembershipRole::Master, (string) Seed::db()->table('agent_turns')->where('id', $turn)->value('session_id'), $turn);
        $owner = issueRef($kit, AgentRefType::Staff, $this->s['owner']['staff']);

        expect(propose($kit, ProposeDayOffTool::class, ['date_from' => '2026-12-09', 'master_ref' => $owner]))
            ->toMatchArray(['ok' => false, 'error' => 'master_not_allowed'])
            ->and(propose($kit, ProposeDayOffTool::class, ['date_from' => '2026-12-09']))->toMatchArray(['ok' => true]);
    });
});

describe('turns', function () {
    it('escalates to the stronger model after two invalid proposals in a row and starts the plan anew', function () {
        $sequence = Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'propose_cancel', 'arguments' => ['appointment_ref' => 'a42', 'reason' => 'client_cancelled']]], cost: 0.0001))
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'propose_day_off', 'arguments' => ['date_from' => 'завтра']]], cost: 0.0001))
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'propose_day_off', 'arguments' => ['date_from' => '2026-12-09']]], model: 'openai/gpt-6.1-terra', cost: 0.002, provider: 'Azure'))
            ->push(OpenRouterFake::completion('Пропоную вихідний у середу — підтвердіть у картці.', model: 'openai/gpt-6.1-terra', cost: 0.002, provider: 'Azure'));
        Http::fake([OpenRouterFake::BASE.'/chat/completions' => $sequence]);

        app('auth')->forgetGuards();
        $id = $this->withToken($this->s['token'])->postJson('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => 'Закрий середу',
        ])->assertStatus(202)->json('data.id');
        $turn = DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $id)->sole();
        $requests = OpenRouterFake::sent('chat/completions')->all();
        $plans = DB::connection('pgsql_migrator')->table('action_plans')->where('turn_id', $id)->get();

        expect($requests)->toHaveCount(4)
            ->and($requests[1]['models'])->toBe(['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'])
            ->and($requests[2]['models'])->toBe(['openai/gpt-6.1-terra'])
            ->and($turn->status)->toBe('completed')
            ->and((bool) $turn->escalated)->toBeTrue()
            ->and($turn->plan_id)->not->toBeNull()
            ->and($plans->pluck('status')->sort()->values()->all())->toBe(['proposed'])
            ->and(array_column($this->events->summary(), 'type'))->toContain('turn.plan');
    });

    it('ends the turn with a clarification question', function () {
        Http::fake([OpenRouterFake::BASE.'/chat/completions' => Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'ask_clarification', 'arguments' => ['question' => 'На який день закрити?', 'options' => ['Середа', 'Четвер']]]]))
            ->push(OpenRouterFake::completion(''))]);

        app('auth')->forgetGuards();
        $id = $this->withToken($this->s['token'])->postJson('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => 'Закрий день',
        ])->assertStatus(202)->json('data.id');
        app('auth')->forgetGuards();
        $turn = $this->withToken($this->s['token'])->getJson("/api/v1/agent/turns/{$id}")->json('data');
        $events = collect($this->events->summary())->keyBy('type');

        expect($turn['clarification'])->toBe(['question' => 'На який день закрити?', 'options' => ['Середа', 'Четвер']])
            ->and($turn['message'])->toBe('На який день закрити?')
            ->and($turn['plan_id'])->toBeNull()
            ->and($events['turn.clarification']['data'])->toMatchArray(['question' => 'На який день закрити?', 'options' => ['Середа', 'Четвер']]);
    });

    it('records the corrected transcript as feedback', function () {
        config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
        Http::fake();
        $voiced = AgentTurns::create($this->s['owner'], ['transcript' => 'запиши лєну']);

        app('auth')->forgetGuards();
        $this->withToken($this->s['token'])->postJson('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => 'запиши Лену', 'corrects_turn_id' => $voiced,
        ])->assertStatus(202);

        expect(DB::connection('pgsql_migrator')->table('ai_feedback')->where('turn_id', $voiced)->first())
            ->toMatchObject(['kind' => 'transcript_corrected'])
            ->and(json_decode(DB::connection('pgsql_migrator')->table('ai_feedback')->where('turn_id', $voiced)->value('diff'), true))
            ->toBe(['after' => 'запиши Лену', 'before' => 'запиши лєну']);
    });
});
