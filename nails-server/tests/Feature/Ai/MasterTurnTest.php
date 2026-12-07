<?php

use App\Modules\Ai\Agent\MasterTurn;
use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\AgentResult;
use App\Modules\Ai\Enums\AgentRefType;
use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Jobs\RunMasterTurn;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Realtime\RecordingRealtimePublisher;
use Tests\Support\Schema\Seed;

/*
 * Хід агента майстра (задача 1.5.5; арх. 8.5.1–8.5.3, 7.7): POST /agent/turns → RunMasterTurn (черга sync у тестах) →
 * розпізнавання → AgentGateway з інструментами читання → turn.* у топік користувача й GET /agent/turns/{id}.
 * Справжній драйвер OpenRouter на фейковому транспорті з відповідями за документацією (OpenRouterFake).
 *
 * Критерії плану: сценарій 2 ТЗ («який доступний час є на манікюр післязавтра після обіду?») повертає turn.answer з
 * правильними слотами; вигаданий ref відхиляється; чужий тенант недосяжний.
 */

const TURN_COMPLETIONS = OpenRouterFake::BASE.'/chat/completions';
const TURN_TRANSCRIPTIONS = OpenRouterFake::BASE.'/audio/transcriptions';

beforeEach(function () {
    Sleep::fake();
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    $this->events = RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Sleep::fake(false);
});

/**
 * @param  array<string, mixed>  $body
 */
function postTurn(object $test, array $body = [], ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->s['token'])->postJson('/api/v1/agent/turns', array_merge([
        'client_turn_id' => (string) Str::uuid7(),
        'input' => 'text',
        'text' => 'Що в мене завтра?',
    ], $body));
}

function getTurn(object $test, string $id, ?string $token = null): TestResponse
{
    app('auth')->forgetGuards();
    $test->flushHeaders();

    return $test->withToken($token ?? $test->s['token'])->getJson("/api/v1/agent/turns/{$id}");
}

/** Тіла запитів до chat/completions. */
function turnRequests(): array
{
    return OpenRouterFake::sent('chat/completions')->all();
}

/**
 * Події ходу: [type, data] у порядку публікації.
 *
 * @return list<array{string, array<string, mixed>}>
 */
function turnEvents(object $test): array
{
    return array_map(fn (array $e): array => [$e['type'], $e['data']], $test->events->summary());
}

/**
 * Вікна GET /availability на дату для послуги: 'HH:MM' → recommended.
 *
 * @return array<string, bool>
 */
function manualSlots(object $test, string $service, string $date): array
{
    app('auth')->forgetGuards();
    $test->flushHeaders();
    $response = $test->withToken($test->s['token'])->getJson("/api/v1/availability?service={$service}&from={$date}&to={$date}")->assertOk();
    $slots = [];

    foreach ($response->json('data.days.0.slots') as $slot) {
        $slots[CarbonImmutable::parse($slot['start'])->setTimezone('Europe/Kyiv')->format('H:i')] = $slot['recommended'];
    }

    return $slots;
}

describe('scenario 2 of the spec', function () {
    it('answers «which time is free for a manicure the day after tomorrow after lunch» with the slots of the availability engine', function () {
        $question = 'який доступний час є на манікюр післязавтра після обіду?';
        Http::fake([TURN_COMPLETIONS => Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [
                ['name' => 'find_free_slots', 'arguments' => ['service_refs' => ['s1'], 'date_from' => '2026-12-08', 'part_of_day' => 'after_lunch']],
                ['name' => 'find_free_slots', 'arguments' => ['service_refs' => ['s2'], 'date_from' => '2026-12-08', 'part_of_day' => 'after_lunch']],
            ], cost: 0.000412, id: 'gen-s2-1'))
            ->push(OpenRouterFake::completion('Вівторок після обіду: без покриття — з 14:00, з покриттям — є вікна, дивіться картку.', cost: 0.000388, id: 'gen-s2-2')),
        ]);

        $accepted = postTurn($this, ['text' => $question, 'context' => ['screen' => 'today']])->assertStatus(202);
        $turnId = $accepted->json('data.id');

        expect($accepted->json('data.status'))->toBe('queued')
            ->and($accepted->json('data.client_turn_id'))->toBeString();

        $turn = getTurn($this, $turnId)->assertOk()->json('data');
        $card = $turn['answer'];
        $plain = array_filter(manualSlots($this, $this->s['services']['plain'], '2026-12-08'), fn (bool $r, string $t): bool => $t >= '14:00', ARRAY_FILTER_USE_BOTH);
        $gel = array_filter(manualSlots($this, $this->s['services']['gel'], '2026-12-08'), fn (bool $r, string $t): bool => $t >= '14:00', ARRAY_FILTER_USE_BOTH);
        $chips = fn (array $block): array => collect($block['slots'])->mapWithKeys(fn (array $slot): array => [$slot['time'] => $slot['recommended']])->all();

        expect($turn['status'])->toBe('completed')
            ->and($turn['transcript'])->toBe($question)
            ->and($turn['message'])->toStartWith('Вівторок після обіду')
            ->and($turn['error'])->toBeNull()
            ->and($card['card_schema'])->toBe(1)
            ->and($card['kind'])->toBe('answer')
            ->and($card['title'])->toBe('Вт, 8 грудня, після 14:00')
            ->and($card['blocks'])->toHaveCount(2)
            ->and($card['blocks'][0]['type'])->toBe('slot_chips')
            ->and($card['blocks'][0]['label'])->toBe('Манікюр без покриття (1 год)')
            ->and($card['blocks'][1]['label'])->toBe('Манікюр з покриттям (1,5 год)')
            // Ті самі слоти, що показує ручний інтерфейс (GET /availability) після 14:00, з тими самими ★.
            ->and($chips($card['blocks'][0]))->toBe($plain)
            ->and($chips($card['blocks'][1]))->toBe($gel)
            ->and($plain)->not->toBe([])
            // 15:00–16:30 — запис Марти: ні 60-хвилинний, ні 90-хвилинний манікюр туди не стає.
            ->and(array_keys($chips($card['blocks'][0])))->not->toContain('15:00', '16:00', '13:00')
            ->and(array_keys($chips($card['blocks'][0])))->toContain('14:00')
            ->and($card['blocks'][0]['service_id'])->toBe($this->s['services']['plain'])
            ->and($card['blocks'][0]['slots'][0]['start'])->toBe('2026-12-08T14:00:00+02:00')
            ->and($card['blocks'][0]['slots'][0]['staff_id'])->toBe($this->s['owner']['staff'])
            ->and($card['blocks'][0]['fallback_text'])->toStartWith('Манікюр без покриття (1 год): 14:00');

        // Події ходу в топік користувача: прийнято → статуси → картка → текст → завершено.
        $events = turnEvents($this);
        $types = array_column($events, 0);

        expect($types)->toBe(['turn.accepted', 'turn.status', 'turn.status', 'turn.status', 'turn.answer', 'turn.message', 'turn.completed'])
            ->and($events[2][1]['text'])->toBe('Шукаю вільний час вт, 8 грудня…')
            ->and($events[4][1]['card']['title'])->toBe('Вт, 8 грудня, після 14:00')
            ->and(array_unique(array_column($events, 1), SORT_REGULAR)[0]['turn_id'])->toBe($turnId)
            ->and($this->events->published[0]->topics)->toBe(["https://example.ua/rt/t/{$this->s['tenant']}/u/{$this->s['owner']['user']}"]);

        // Що бачила модель: каталог з ref у системному повідомленні, календар і команда — у повідомленні користувача.
        $first = turnRequests()[0];
        $system = $first['messages'][0]['content'][0]['text'];
        $user = collect($first['messages'])->last()['content'];

        expect($system)->toContain('- s1 · Манікюр без покриття · 1 год · 400')
            ->toContain('- s2 · Манікюр з покриттям · покриття · 1,5 год · 650')
            ->toContain('Хто говорить: майстер (працює сама, соло)')
            ->and($user)->toContain('Зараз: 2026-12-06 10:15, неділя')
            ->toContain('- 2026-12-08 вт — післязавтра, наступний тиждень')
            ->toContain('- 2026-12-08 вт: 09:00–18:00, перерва 13:00–14:00 · записів 2')
            ->toContain('- 2026-12-06 нд: вихідний')
            ->toContain('Дата, якщо її не названо: 2026-12-07 (найближчий робочий день).')
            ->toContain('Команда майстра: «'.$question.'»')
            ->and($first['session_id'])->toBe($turnId)
            // Читання (1.5.5) і пропозиції плану (1.5.6).
            ->and(collect($first['tools'])->pluck('function.name')->sort()->values()->all())->toBe([
                'ask_clarification', 'check_slot', 'draft_broadcast', 'find_clients', 'find_free_slots', 'get_appointments',
                'get_booking_rules', 'get_client', 'get_day', 'get_recent_actions', 'get_schedule', 'get_services', 'get_stats',
                'propose_block_client', 'propose_block_time', 'propose_booking', 'propose_bulk_cancel', 'propose_cancel',
                'propose_create_client', 'propose_day_off', 'propose_reschedule', 'propose_schedule_override', 'propose_undo_last',
                'propose_weekly_template', 'remove_plan_item',
            ])
            // Результати інструментів у другому кроці — з ref, без uuid.
            ->and(json_encode(turnRequests()[1]['messages']))->not->toContain($this->s['services']['plain']);

        $row = DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $turnId)->sole();
        $steps = DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get();

        expect($steps)->toHaveCount(2)
            ->and($steps[0]->generation_id)->toBe('gen-s2-1')
            ->and(json_decode($steps[0]->tool_calls, true)[1]['arguments']['service_refs'])->toBe(['s2'])
            ->and(json_decode($steps[0]->tool_results, true)[0]['result']['ok'])->toBeTrue()
            ->and($steps[1]->finish_reason)->toBe('stop')
            ->and((int) $row->cost_micros)->toBe(412 + 388)
            ->and($row->model)->toBe('anthropic/claude-haiku-5.5')
            ->and($row->prompt_version)->toStartWith('master-3:')
            ->and($row->tools_version)->toHaveLength(12)
            ->and(json_decode($row->stage_latencies, true))->toHaveKeys(['queue_ms', 'agent_ms', 'total_ms'])
            ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('turn_id', $turnId)->count())->toBe(2);
    });
});

describe('context', function () {
    it('tells the model about the appointments left on a day that was closed', function () {
        // Вівторок 08.12 закрито винятком «вихідний», а два записи (Оля 11:00, Марта 15:00) лишились.
        app('auth')->forgetGuards();
        $this->withToken($this->s['token'])
            ->postJson("/api/v1/staff/{$this->s['owner']['staff']}/schedule/exceptions", ['date_from' => '2026-12-08', 'mode' => 'day_off'])
            ->assertCreated();
        Http::fake([TURN_COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.'))]);

        postTurn($this, ['text' => 'що в мене у вівторок?'])->assertStatus(202);
        $user = collect(turnRequests()[0]['messages'])->last()['content'];

        expect($user)->toContain('- 2026-12-08 вт: вихідний · записів 2')
            // Вихідний без записів — як і був, без лічильника.
            ->toContain('- 2026-12-06 нд: вихідний'.PHP_EOL)
            ->toContain('- 2026-12-07 пн: 09:00–18:00, перерва 13:00–14:00 · записів 1');
    });
});

describe('refs', function () {
    it('rejects an invented ref and a ref issued by another session, and the model can recover', function () {
        // Інша сесія того самого тенанта видала c1 клієнтці Ірині.
        $other = MasterScenario::kit($this->s['owner']);
        $other->db->run($this->s['tenant'], fn ($db) => $other->ctx->refs->ref($db, AgentRefType::Client, $this->s['clients']['iryna']));
        // Сесія закінчилася годину тому — нова команда відкриє нову сесію з власними ref.
        Seed::db()->table('agent_sessions')->where('id', $other->ctx->sessionId)->update(['last_activity_at' => CarbonImmutable::now()->subHour()]);

        Http::fake([TURN_COMPLETIONS => Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [
                ['name' => 'get_client', 'arguments' => ['client_ref' => 'c9']],
                ['name' => 'get_client', 'arguments' => ['client_ref' => 'c1']],
                ['name' => 'get_day', 'arguments' => ['date' => '2026-12-08', 'master_ref' => 'm7']],
            ]))
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'find_clients', 'arguments' => ['query' => 'Ірина']]]))
            ->push(OpenRouterFake::completion('Ірина Савчук, остання — запис на завтра.')),
        ]);

        $turnId = postTurn($this, ['text' => 'Коли записана Ірина?'])->assertStatus(202)->json('data.id');
        $second = turnRequests()[1];
        $toolMessages = collect($second['messages'])->filter(fn (array $m): bool => in_array($m['role'], ['tool', 'tool_result'], true))->values();
        $steps = DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get();
        $firstResults = json_decode($steps[0]->tool_results, true);

        expect($firstResults[0]['result'])->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
            ->and($firstResults[0]['result']['message_uk'])->toContain('«c9»')
            ->and($firstResults[1]['result'])->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
            ->and($firstResults[2]['result'])->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
            ->and($toolMessages->pluck('content')->implode(' '))->toContain('unknown_ref')
            ->and(json_decode($steps[1]->tool_results, true)[0]['result']['candidates'][0]['name'])->toBe('Ірина Савчук')
            ->and(getTurn($this, $turnId)->json('data.status'))->toBe('completed');
    });
});

describe('isolation', function () {
    it('never reaches another tenant: its clients, appointments, refs and turns', function () {
        $saved = $this->s;
        $other = MasterScenario::create();
        $this->s = $saved;
        CarbonImmutable::setTestNow(CarbonImmutable::parse(MasterScenario::NOW, MasterScenario::TZ));

        // Сесія B видала ref c1 клієнтці B.
        $kitB = MasterScenario::kit($other['owner']);
        $refB = $kitB->db->run($other['tenant'], fn ($db) => $kitB->ctx->refs->ref($db, AgentRefType::Client, $other['clients']['nadia_k']));
        Seed::db()->table('clients')->where('id', $other['clients']['nadia_k'])->update(['display_name' => 'Надія Чужа']);

        Http::fake([TURN_COMPLETIONS => Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [
                ['name' => 'find_clients', 'arguments' => ['query' => 'Надія Чужа']],
                ['name' => 'get_client', 'arguments' => ['client_ref' => $refB]],
                ['name' => 'get_appointments', 'arguments' => ['date_from' => '2026-12-07', 'date_to' => '2026-12-08', 'status' => 'any']],
            ]))
            ->push(OpenRouterFake::completion('Такої клієнтки немає.')),
        ]);

        $turnId = postTurn($this, ['text' => 'Знайди Надію Чужу'])->assertStatus(202)->json('data.id');
        $steps = DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get();
        $results = json_decode($steps[0]->tool_results, true);
        $everything = json_encode(turnRequests(), JSON_UNESCAPED_UNICODE).$steps->pluck('tool_results')->implode('');

        expect($results[0]['result']['candidates'])->toBe([])
            ->and($results[1]['result'])->toMatchArray(['ok' => false, 'error' => 'unknown_ref'])
            ->and(collect($results[2]['result']['appointments'])->pluck('client.name')->all())->toBe(['Ірина Савчук', 'Оля Мороз', 'Марта Кравець'])
            ->and($everything)->not->toContain($other['tenant']);

        foreach ([...array_values($other['clients']), ...array_values($other['appointments']), $other['owner']['staff']] as $id) {
            expect($everything)->not->toContain($id);
        }

        // Хід B через API — 404; хід A токеном B — теж 404.
        $turnB = Seed::db()->table('agent_turns')->insertGetId([
            'tenant_id' => $other['tenant'], 'actor' => 'master_agent', 'session_id' => $kitB->ctx->sessionId, 'user_id' => $other['owner']['user'],
            'staff_id' => $other['owner']['staff'], 'client_turn_id' => (string) Str::uuid7(), 'input_type' => 'text', 'status' => 'completed',
        ]);

        getTurn($this, (string) $turnB)->assertNotFound();
        getTurn($this, $turnId, $other['token'])->assertNotFound();
        app('auth')->forgetGuards();
        $this->withToken($other['token'])->postJson("/api/v1/agent/turns/{$turnId}/cancel")->assertNotFound();
    });
});

describe('turn lifecycle', function () {
    it('replays the same client_turn_id, keeps one active turn per user and cancels', function () {
        Bus::fake([RunMasterTurn::class]);
        $key = (string) Str::uuid7();

        $first = postTurn($this, ['client_turn_id' => $key, 'text' => 'Що завтра?'])->assertStatus(202)->json('data');
        $again = postTurn($this, ['client_turn_id' => $key, 'text' => 'Що завтра?'])->assertStatus(202)->json('data');
        $second = postTurn($this, ['text' => 'А післязавтра?'])->assertStatus(202)->json('data');

        Bus::assertDispatchedTimes(RunMasterTurn::class, 2);

        expect($again['id'])->toBe($first['id'])
            ->and(getTurn($this, $first['id'])->json('data.status'))->toBe('cancelled')
            ->and($second['status'])->toBe('queued')
            ->and(DB::connection('pgsql_migrator')->table('agent_turns')->where('tenant_id', $this->s['tenant'])->count())->toBe(2)
            // Обидві команди — в одній сесії (пауза менше 10 хв).
            ->and(DB::connection('pgsql_migrator')->table('agent_sessions')->where('tenant_id', $this->s['tenant'])->count())->toBe(1);

        app('auth')->forgetGuards();
        $cancelled = $this->withToken($this->s['token'])->postJson("/api/v1/agent/turns/{$second['id']}/cancel")->assertOk()->json('data');

        expect($cancelled['status'])->toBe('cancelled');

        // Задача скасованого ходу нічого не робить і нічого не публікує.
        Http::fake();
        app(RunMasterTurn::class, ['tenant' => $this->s['tenant'], 'turnId' => $second['id']])->handle(app(MasterTurn::class));

        Http::assertNothingSent();
        expect($this->events->published)->toBe([])
            ->and(getTurn($this, $second['id'])->json('data.status'))->toBe('cancelled');

        // Через 10 хв тиші — нова сесія.
        CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(11));
        postTurn($this)->assertStatus(202);

        expect(DB::connection('pgsql_migrator')->table('agent_sessions')->where('tenant_id', $this->s['tenant'])->count())->toBe(2);
    });

    it('stops the turn when it is cancelled between steps and publishes nothing after that', function () {
        $turnId = null;
        Http::fake([TURN_COMPLETIONS => function () use (&$turnId) {
            Seed::db()->table('agent_turns')->where('id', $turnId ?? Seed::db()->table('agent_turns')->orderByDesc('created_at')->value('id'))->update(['status' => 'cancelled']);

            return Http::response(OpenRouterFake::completion(toolCalls: [['name' => 'get_day', 'arguments' => ['date' => '2026-12-08']]]));
        }]);

        $turnId = postTurn($this)->assertStatus(202)->json('data.id');

        expect(turnRequests())->toHaveCount(1)
            ->and(array_column(turnEvents($this), 0))->not->toContain('turn.answer', 'turn.message', 'turn.completed', 'turn.failed')
            ->and(getTurn($this, $turnId)->json('data.status'))->toBe('cancelled')
            ->and(DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->count())->toBe(1)
            ->and((int) DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $turnId)->value('cost_micros'))->toBe(412);
    });

    it('validates the command and the context of the screen', function () {
        postTurn($this, ['input' => 'voice_server', 'text' => null])->assertUnprocessable()->assertJsonValidationErrors(['audio']);
        postTurn($this, ['input' => 'text', 'text' => ''])->assertUnprocessable()->assertJsonValidationErrors(['text']);
        postTurn($this, ['client_turn_id' => 'nope'])->assertUnprocessable()->assertJsonValidationErrors(['client_turn_id']);
        postTurn($this, ['context' => ['appointment_id' => (string) Str::uuid7()]])->assertUnprocessable()->assertJsonValidationErrors(['context.appointment_id']);
        postTurn($this, ['context' => ['unknown' => 'x']])->assertUnprocessable()->assertJsonValidationErrors(['context']);

        expect(DB::connection('pgsql_migrator')->table('agent_turns')->where('tenant_id', $this->s['tenant'])->count())->toBe(0);
    });

    it('refuses a command when the credits or the daily AI limit are exhausted', function () {
        Bus::fake([RunMasterTurn::class]);
        // Тенант без нарахованих кредитів.
        $broke = MasterApi::member('owner');

        postTurn($this, token: MasterApi::token($broke['user'], $broke['tenant']))
            ->assertStatus(402)->assertJsonPath('code', 'credits_exhausted')->assertJsonPath('detail', 'Кредити AI вичерпано. Дії можна виконати вручну.');

        Credits::allowance($this->s['tenant'], dailyAiUsd: '0.001');

        postTurn($this)->assertStatus(429)->assertJsonPath('code', 'ai_daily_limit');
        Bus::assertNotDispatched(RunMasterTurn::class);
    });
});

describe('outcomes', function () {
    it('fails the turn with turn_budget_exceeded when the next step would exceed the run budget', function () {
        Credits::allowance($this->s['tenant'], budgets: ['master_turn' => '0.006']);
        Http::fake([TURN_COMPLETIONS => Http::sequence()
            ->push(OpenRouterFake::completion(toolCalls: [['name' => 'get_day', 'arguments' => ['date' => '2026-12-08']]], cost: 0.004)),
        ]);

        $turnId = postTurn($this)->assertStatus(202)->json('data.id');
        $turn = getTurn($this, $turnId)->json('data');

        expect($turn['status'])->toBe('failed')
            ->and($turn['error'])->toBe(['code' => 'turn_budget_exceeded', 'message' => 'Команда вийшла задовгою — спробуйте розбити на частини.'])
            ->and(collect(turnEvents($this))->last())->toBe(['turn.failed', ['turn_id' => $turnId, 'code' => 'turn_budget_exceeded', 'message' => 'Команда вийшла задовгою — спробуйте розбити на частини.']]);
    });

    it('escalates to the stronger model when the steps run out and finishes the same turn', function () {
        $loop = OpenRouterFake::completion(toolCalls: [['name' => 'get_day', 'arguments' => ['date' => '2026-12-08']]], cost: 0.0001);
        $sequence = Http::sequence();

        foreach (range(1, 8) as $i) {
            $sequence->push($loop);
        }

        $sequence->push(OpenRouterFake::completion('Завтра два записи.', model: 'openai/gpt-6.1-terra', cost: 0.002, provider: 'Azure'));
        Http::fake([TURN_COMPLETIONS => $sequence]);

        $turnId = postTurn($this)->assertStatus(202)->json('data.id');
        $requests = turnRequests();
        $row = DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $turnId)->sole();
        $steps = DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get();

        expect($requests)->toHaveCount(9)
            ->and($requests[0]['models'])->toBe(['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'])
            ->and($requests[8]['models'])->toBe(['openai/gpt-6.1-terra'])
            ->and($requests[8]['max_completion_tokens'])->toBe(1024)
            ->and($row->status)->toBe('completed')
            ->and((bool) $row->escalated)->toBeTrue()
            ->and($row->model)->toBe('openai/gpt-6.1-terra')
            ->and($steps)->toHaveCount(9)
            ->and($steps->pluck('seq')->map(fn ($v) => (int) $v)->all())->toBe(range(1, 9))
            ->and((bool) $steps[8]->escalated)->toBeTrue()
            ->and((bool) $steps[7]->escalated)->toBeFalse()
            ->and(array_column(turnEvents($this), 1))->toContain(['turn_id' => $turnId, 'text' => 'Перевіряю ще раз уважніше…']);
    });

    it('fails with ai_unavailable when OpenRouter keeps failing', function () {
        Http::fake([TURN_COMPLETIONS => OpenRouterFake::error(503)]);

        $turnId = postTurn($this)->assertStatus(202)->json('data.id');

        expect(getTurn($this, $turnId)->json('data.error.code'))->toBe('ai_unavailable')
            // Один повтор на 5xx (арх. 8.2), далі хід завершується без нових спроб.
            ->and(turnRequests())->toHaveCount(2);
    });

    it('fails with credits_exhausted or ai_daily_limit when the credits run out during the turn', function (Throwable $refusal, string $code) {
        app()->bind(AgentGateway::class, fn () => new class($refusal) implements AgentGateway
        {
            public function __construct(private Throwable $refusal) {}

            public function run(AgentRequest $request): AgentResult
            {
                throw $this->refusal;
            }
        });

        $turnId = postTurn($this)->assertStatus(202)->json('data.id');

        expect(getTurn($this, $turnId)->json('data.error.code'))->toBe($code)
            ->and(collect(turnEvents($this))->last()[1]['code'])->toBe($code);
    })->with([
        'credits' => [new InsufficientCredits('t'), 'credits_exhausted'],
        'daily limit' => [new DailyAiLimitExceeded('t'), 'ai_daily_limit'],
    ]);
});

describe('voice', function () {
    beforeEach(function () {
        Storage::fake('voice');
    });

    it('stores the audio, recognises it with the member vocabulary and publishes the transcript before the answer', function () {
        Http::fake([
            TURN_TRANSCRIPTIONS => OpenRouterFake::sttResponse(OpenRouterFake::transcription('запиши Лену на пятнадцяту годину нігті'), 'gen-stt-1'),
            TURN_COMPLETIONS => Http::sequence()
                ->push(OpenRouterFake::completion(toolCalls: [['name' => 'find_clients', 'arguments' => ['query' => 'Лена']]]))
                ->push(OpenRouterFake::completion('Знайшла Олену Петренко — це її розмовна назва «Лена». Є ще Олена Коваль і Альона Т.')),
        ]);

        $response = $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(),
            'input' => 'voice_server',
            'audio' => UploadedFile::fake()->createWithContent('command.m4a', (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a')),
            'audio_duration_ms' => 2500,
            'context' => json_encode(['screen' => 'today']),
        ], ['Accept' => 'application/json'])->assertStatus(202);
        $turnId = $response->json('data.id');
        $turn = getTurn($this, $turnId)->json('data');
        $voice = DB::connection('pgsql_migrator')->table('voice_inputs')->where('turn_id', $turnId)->sole();
        $events = turnEvents($this);
        $stt = OpenRouterFake::sent('audio/transcriptions')->sole();
        $steps = DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $turnId)->orderBy('seq')->get();
        $candidates = json_decode($steps[0]->tool_results, true)[0]['result']['candidates'];

        expect($turn['status'])->toBe('completed')
            ->and($turn['transcript'])->toBe('запиши Лену на пятнадцяту годину нігті')
            ->and($voice->status)->toBe('transcribed')
            ->and($voice->stt_model)->toBe('elevenlabs/scribe-v2')
            ->and($stt['keyterms'][0])->toBe('Лена')
            ->and(array_slice(array_column($events, 0), 0, 4))->toBe(['turn.accepted', 'turn.status', 'turn.transcript', 'turn.status'])
            ->and($events[0][1]['status'])->toBe('transcribing')
            ->and($events[2][1])->toMatchArray(['text' => 'запиши Лену на пятнадцяту годину нігті', 'stt_model' => 'elevenlabs/scribe-v2', 'fallback_used' => false])
            ->and(collect(turnRequests()[0]['messages'])->last()['content'])->toContain('Команду розпізнано з голосу')
            // Розмовна назва «лена», яку майстер закріпив, — перша й pinned; далі інші Олени й Альона.
            ->and($candidates[0])->toMatchArray(['name' => 'Олена Петренко', 'match' => 'alias', 'pinned' => true, 'phone_tail' => '***45', 'visits' => 3])
            ->and(collect($candidates)->pluck('name')->all())->toContain('Олена Коваль', 'Альона Т.')
            ->and(json_encode($candidates))->not->toContain('380671112245')
            ->and((int) DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $turnId)->value('cost_micros'))->toBe(367 + 412 + 412)
            ->and(json_decode((string) DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $turnId)->value('stage_latencies'), true))->toHaveKey('stt_ms');
    });

    it('fails the turn with stt_failed when no model returns a text and rejects a too long recording', function () {
        Http::fake([TURN_TRANSCRIPTIONS => OpenRouterFake::sttResponse(OpenRouterFake::transcription('', words: false))]);
        $upload = fn (): UploadedFile => UploadedFile::fake()->createWithContent('command.m4a', (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a'));

        $turnId = $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_server', 'audio' => $upload(),
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

        expect(getTurn($this, $turnId)->json('data.error.code'))->toBe('stt_failed')
            ->and(collect(turnEvents($this))->last()[0])->toBe('turn.failed')
            ->and(turnRequests())->toBe([]);

        app('auth')->forgetGuards();
        $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_server',
            'audio' => UploadedFile::fake()->createWithContent('long.wav', voiceWavOf(62_000)),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonPath('errors.audio.0', 'Команда задовга: не більше 60 секунд.');
    });

    it('stores the corrected text of a recognised command with the new text turn', function () {
        Bus::fake([RunMasterTurn::class]);
        $voiceTurn = $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_server',
            'audio' => UploadedFile::fake()->createWithContent('command.m4a', (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a')),
        ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');

        postTurn($this, ['text' => 'запиши Олену на 15:00 корекцію', 'corrects_turn_id' => $voiceTurn])->assertStatus(202);

        expect(DB::connection('pgsql_migrator')->table('voice_inputs')->where('turn_id', $voiceTurn)->value('corrected_text'))->toBe('запиши Олену на 15:00 корекцію')
            ->and(getTurn($this, $voiceTurn)->json('data.status'))->toBe('cancelled');
    });

    it('passes the agent only the time left after speech recognition', function () {
        $requests = new ArrayObject;
        app()->bind(AgentGateway::class, fn () => new class($requests) implements AgentGateway
        {
            public function __construct(private ArrayObject $requests) {}

            public function run(AgentRequest $request): AgentResult
            {
                $this->requests[] = $request;

                return new AgentResult($request->role, 'Добре.', null, [], StopReason::Completed, 0, []);
            }
        });
        Http::fake([TURN_TRANSCRIPTIONS => function () {
            usleep(1_200_000);

            return OpenRouterFake::sttResponse(OpenRouterFake::transcription('що завтра'));
        }]);

        $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
            'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_server',
            'audio' => UploadedFile::fake()->createWithContent('command.m4a', (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a')),
        ], ['Accept' => 'application/json'])->assertStatus(202);

        expect($requests)->toHaveCount(1)
            ->and($requests[0]->timeoutSeconds)->toBeLessThanOrEqual(43)
            ->and($requests[0]->timeoutSeconds)->toBeGreaterThanOrEqual(40)
            ->and($requests[0]->cancelled)->toBeInstanceOf(Closure::class)
            ->and(($requests[0]->cancelled)())->toBeFalse();
    });
});

/** WAV PCM 16 біт моно 16 кГц: $ms мілісекунд тиші. */
function voiceWavOf(int $ms): string
{
    $data = str_repeat("\x00\x00", 16 * $ms);

    return 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'.'fmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($data)).$data;
}
