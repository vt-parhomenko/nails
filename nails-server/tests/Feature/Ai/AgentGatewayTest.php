<?php

use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Data\AgentMessage;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Events\OpenRouterCreditsExhausted;
use App\Modules\Ai\Exceptions\AiUnavailable;
use App\Modules\Ai\Support\TenantHash;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\Ai\FindSlotsTool;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Шлюз агента (задача 1.5.2, арх. 8.2, 8.9): справжній драйвер OpenRouter laravel/ai 1.5.0 на фейковому HTTP-транспорті з
 * відповідями за документацією OpenRouter. Критерії плану: повтори, fallback моделі й зупинка за бюджетом; кожен крок —
 * через CostMeter з фактичною вартістю в usage_events; жоден запит не містить temperature.
 */

const COMPLETIONS = OpenRouterFake::BASE.'/chat/completions';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    Sleep::fake();
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    $this->tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($this->tenant);
    $this->tool = new FindSlotsTool;
    $this->turn = (string) Str::uuid7();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Sleep::fake(false);
});

function masterTurn(object $test, AiRole $role = AiRole::MasterAgent, ?Closure $schema = null): AgentRequest
{
    return new AgentRequest(
        tenantId: $test->tenant,
        role: $role,
        instructions: 'Ти — помічник майстра манікюру. Відповідай українською, коротко.',
        prompt: 'Який доступний час на післязавтра після обіду?',
        history: [new AgentMessage(AgentMessage::USER, 'Привіт'), new AgentMessage(AgentMessage::ASSISTANT, 'Вітаю! Чим допомогти?')],
        tools: $schema === null ? [$test->tool] : [],
        schema: $schema,
        turnId: $test->turn,
    );
}

it('runs a tool step and an answer step through OpenRouter and records the actual cost of each', function () {
    Http::fake([COMPLETIONS => Http::sequence()
        ->push(OpenRouterFake::completion(toolCalls: [['name' => 'find_slots', 'arguments' => ['date' => '2026-12-17', 'part_of_day' => 'afternoon']]], cost: 0.000412, id: 'gen-step-1'))
        ->push(OpenRouterFake::completion('Післязавтра вільно о 14:00 і 15:30.', cost: 0.000388, id: 'gen-step-2', promptTokens: 1400)),
    ]);

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->text)->toBe('Післязавтра вільно о 14:00 і 15:30.')
        ->and($result->stopReason)->toBe(StopReason::Completed)
        ->and($result->costMicros)->toBe(412 + 388)
        ->and($result->models)->toBe(['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'])
        ->and($this->tool->calls)->toBe([['date' => '2026-12-17', 'part_of_day' => 'afternoon']])
        ->and($result->steps)->toHaveCount(2)
        ->and($result->steps[0]->generationId)->toBe('gen-step-1')
        ->and($result->steps[0]->toolCalls[0]['name'])->toBe('find_slots')
        ->and($result->steps[0]->provider)->toBe('Google')
        ->and($result->steps[1]->costMicros)->toBe(388);

    $events = DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->orderBy('created_at')->orderBy('external_id')->get();

    expect($events->pluck('external_id')->all())->toBe(['gen-step-1', 'gen-step-2'])
        ->and($events->pluck('cost_micros')->map(fn ($v) => (int) $v)->all())->toBe([412, 388])
        ->and($events->pluck('cost_status')->unique()->all())->toBe(['final'])
        ->and($events->pluck('provider')->unique()->all())->toBe(['openrouter'])
        ->and($events->pluck('purpose')->unique()->all())->toBe(['master_agent'])
        ->and($events->pluck('turn_id')->unique()->all())->toBe([$this->turn])
        ->and((int) $events[0]->cached_tokens)->toBe(900)
        ->and((int) $events[0]->reasoning_tokens)->toBe(20)
        ->and($result->steps[0]->usageEventId)->toBe($events[0]->id)
        ->and(Credits::balance($this->tenant)['spent'])->toBe(800);

    $payloads = DB::connection('pgsql_migrator')->table('ai_payloads')->where('tenant_id', $this->tenant)->get();
    $request = json_decode((string) $payloads->firstWhere('usage_event_id', $events[1]->id)->request, true);

    expect($payloads)->toHaveCount(2)
        ->and($request['models'])->toBe(['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'])
        ->and(collect($request['messages'])->pluck('role')->all())->toBe(['user', 'assistant', 'user', 'assistant', 'tool_result'])
        ->and($request['messages'][4]['tool_results'][0]['result'])->toContain('14:00')
        ->and(CarbonImmutable::parse($payloads[0]->expires_at)->diffInDays(CarbonImmutable::parse($payloads[0]->created_at), true))->toBe(30.0);
});

it('sends the role chain with ZDR, no data collection, required parameters, the tenant hash and no sampling parameters', function () {
    Http::fake([COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.'))]);

    app(AgentGateway::class)->run(masterTurn($this));

    $body = OpenRouterFake::sent('chat/completions')->sole();

    expect($body['model'])->toBe('anthropic/claude-haiku-5.5')
        ->and($body['models'])->toBe(['anthropic/claude-haiku-5.5', 'mistralai/mistral-large-4-0'])
        ->and($body['provider'])->toBe([
            'zdr' => true,
            'data_collection' => 'deny',
            'require_parameters' => true,
            'allow_fallbacks' => true,
            'max_price' => ['prompt' => '2', 'completion' => '10'],
        ])
        ->and($body['user'])->toBe(TenantHash::of($this->tenant))
        ->and($body['user'])->not->toContain($this->tenant)
        ->and($body['session_id'])->toBe($this->turn)
        ->and($body['max_tokens'])->toBe(1024)
        ->and($body['reasoning'])->toBe(['effort' => 'low'])
        ->and($body['tool_choice'])->toBe('auto')
        ->and($body['tools'][0]['function']['name'])->toBe('find_slots')
        ->and($body)->not->toHaveKeys(['temperature', 'top_p', 'seed', 'max_completion_tokens', 'stream'])
        ->and($body['messages'][0]['role'])->toBe('system')
        ->and($body['messages'][0]['content'][0]['cache_control'])->toBe(['type' => 'ephemeral'])
        ->and(collect($body['messages'])->pluck('role')->all())->toBe(['system', 'user', 'assistant', 'user']);

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer sk-or-v1-test'));
});

it('records the model that actually answered when OpenRouter falls back to the next model of models[]', function () {
    Http::fake([COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.', model: 'mistralai/mistral-large-4-0', cost: 0.0019, provider: 'Mistral'))]);

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->model())->toBe('mistralai/mistral-large-4-0')
        ->and($result->steps[0]->provider)->toBe('Mistral')
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->value('model'))->toBe('mistralai/mistral-large-4-0')
        ->and(Credits::balance($this->tenant)['spent'])->toBe(1_900);
});

it('retries once after a 5xx with a pause of 0.5 to 1.5 seconds', function () {
    Http::fake([COMPLETIONS => Http::sequence()
        ->push(['error' => ['code' => 503, 'message' => 'Provider overloaded']], 503)
        ->push(OpenRouterFake::completion('Добре.', id: 'gen-after-retry')),
    ]);

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->steps)->toHaveCount(1)
        ->and($result->steps[0]->generationId)->toBe('gen-after-retry')
        ->and(OpenRouterFake::sent('chat/completions'))->toHaveCount(2);

    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds >= 500 && $duration->totalMilliseconds <= 1500);
});

it('retries a 429 and a connection error but gives up after the one retry', function () {
    Http::fake([COMPLETIONS => Http::sequence()->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)->push(['error' => ['code' => 502, 'message' => 'Bad gateway']], 502)]);

    expect(fn () => app(AgentGateway::class)->run(masterTurn($this)))
        ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe(AiUnavailable::UNAVAILABLE));

    expect(OpenRouterFake::sent('chat/completions'))->toHaveCount(2)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->count())->toBe(0);
});

it('never retries 400, 401 and 403', function (int $status, string $reason) {
    Http::fake([COMPLETIONS => OpenRouterFake::error($status, 'No endpoints found that can handle the requested parameters.')]);

    expect(fn () => app(AgentGateway::class)->run(masterTurn($this)))
        ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe($reason));

    expect(OpenRouterFake::sent('chat/completions'))->toHaveCount(1);
    Sleep::assertNeverSlept();
})->with([
    [400, AiUnavailable::REJECTED],
    [401, AiUnavailable::NOT_CONFIGURED],
    [403, AiUnavailable::REJECTED],
]);

it('alerts the system owner once an hour when OpenRouter answers 402', function () {
    Event::fake([OpenRouterCreditsExhausted::class]);
    Http::fake([COMPLETIONS => OpenRouterFake::error(402, 'Insufficient credits. Add more using https://openrouter.ai/credits')]);

    foreach ([1, 2] as $attempt) {
        expect(fn () => app(AgentGateway::class)->run(masterTurn($this)))
            ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe(AiUnavailable::PROVIDER_CREDITS));
    }

    Event::assertDispatchedTimes(OpenRouterCreditsExhausted::class, 1);
    expect(OpenRouterFake::sent('chat/completions'))->toHaveCount(2);
});

it('stops the turn before a step whose worst cost would exceed the run budget', function () {
    // Найгірший крок: ~70 вхідних токенів × $0.70/1M + 1024 × $2.10/1M (Mistral Large 4 — найдорожча модель ланцюжка) ≈ $0.0022.
    Credits::allowance($this->tenant, budgets: ['master_turn' => '0.003']);
    Http::fake([COMPLETIONS => Http::sequence()
        ->push(OpenRouterFake::completion(toolCalls: [['name' => 'find_slots', 'arguments' => ['date' => '2026-12-17']]], cost: 0.0012))
        ->push(OpenRouterFake::completion('Не має бути викликано.')),
    ]);

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->stopReason)->toBe(StopReason::Budget)
        ->and($result->steps)->toHaveCount(1)
        ->and($result->costMicros)->toBe(1_200)
        ->and(OpenRouterFake::sent('chat/completions'))->toHaveCount(1);
});

it('does not call OpenRouter when even the first step does not fit the run budget', function () {
    Credits::allowance($this->tenant, budgets: ['master_turn' => '0.001']);
    Http::fake();

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->stopReason)->toBe(StopReason::Budget)
        ->and($result->steps)->toBe([])
        ->and($result->text)->toBe('');
    Http::assertNothingSent();
});

it('stops the turn before a step that would start too close to the turn deadline', function () {
    Http::fake();
    $request = masterTurn($this);

    $result = app(AgentGateway::class)->run(new AgentRequest(
        $request->tenantId, $request->role, $request->instructions, $request->prompt, tools: $request->tools, timeoutSeconds: 3,
    ));

    expect($result->stopReason)->toBe(StopReason::Timeout)->and($result->steps)->toBe([]);
    Http::assertNothingSent();
});

it('does not call OpenRouter without credits or over the daily AI limit', function () {
    Http::fake();
    $other = MasterApi::member('owner')['tenant'];

    expect(fn () => app(AgentGateway::class)->run(new AgentRequest($other, AiRole::MasterAgent, 'x', 'y')))->toThrow(InsufficientCredits::class);

    Credits::allowance($this->tenant, dailyAiUsd: '0.001');

    expect(fn () => app(AgentGateway::class)->run(masterTurn($this)))->toThrow(DailyAiLimitExceeded::class);
    Http::assertNothingSent();
});

it('estimates a step without usage.cost and finalizes it from /generation', function () {
    Http::fake([
        COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.', cost: null, id: 'gen-no-cost', promptTokens: 1000, completionTokens: 100)),
        OpenRouterFake::BASE.'/generation*' => Http::response(['data' => ['id' => 'gen-no-cost', 'total_cost' => 0.000155, 'model' => 'anthropic/claude-haiku-5.5', 'provider_name' => 'Google']]),
    ]);

    $result = app(AgentGateway::class)->run(masterTurn($this));
    $event = DB::connection('pgsql_migrator')->table('usage_events')->where('external_id', 'gen-no-cost')->first();

    // Оцінка: 1000 × $0.10/1M + 100 × $0.50/1M = $0.00015 (найдорожчий ZDR-ендпоінт Haiku); факт із /generation — $0.000155.
    expect($result->steps[0]->costMicros)->toBe(150)
        ->and($result->steps[0]->costStatus->value)->toBe('estimated')
        ->and($event->cost_status)->toBe('final')
        ->and((int) $event->cost_micros)->toBe(155)
        ->and(Credits::balance($this->tenant)['spent'])->toBe(155);

    Http::assertSent(fn ($request) => str_starts_with($request->url(), OpenRouterFake::BASE.'/generation?id=gen-no-cost'));
});

it('sends max_completion_tokens instead of max_tokens when the chain supports only it', function () {
    Http::fake([COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.', model: 'openai/gpt-6.1-terra', provider: 'Azure'))]);

    app(AgentGateway::class)->run(masterTurn($this, AiRole::MasterAgentEscalation));

    $body = OpenRouterFake::sent('chat/completions')->sole();

    expect($body['models'])->toBe(['openai/gpt-6.1-terra'])
        ->and($body['max_completion_tokens'])->toBe(1024)
        ->and($body)->not->toHaveKeys(['max_tokens', 'temperature', 'top_p']);
});

it('returns the structured verdict of a guard with a strict schema and the shared seed', function () {
    Http::fake([COMPLETIONS => Http::response(OpenRouterFake::completion(
        '{"verdict":"benign","confidence":0.97}', model: 'openai/gpt-6-luna', provider: 'Azure',
    ))]);
    $schema = fn (JsonSchema $schema): array => [
        'verdict' => $schema->string()->enum(['benign', 'suspicious', 'injection'])->required(),
        'confidence' => $schema->number()->required(),
    ];

    $result = app(AgentGateway::class)->run(masterTurn($this, AiRole::GuardS1, $schema));
    $body = OpenRouterFake::sent('chat/completions')->sole();

    expect($result->structured)->toBe(['verdict' => 'benign', 'confidence' => 0.97])
        ->and($body['models'])->toBe(['openai/gpt-6-luna', 'google/gemma-4-31b-it'])
        ->and($body['response_format']['type'])->toBe('json_schema')
        ->and($body['response_format']['json_schema']['strict'])->toBeTrue()
        ->and($body['seed'])->toBe(7)
        ->and($body['max_completion_tokens'])->toBe(300)
        ->and($body)->not->toHaveKeys(['tools', 'max_tokens', 'temperature', 'reasoning'])
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->value('purpose'))->toBe('guard');
});

it('uses the model overrides of the tenant', function () {
    DB::connection('pgsql_migrator')->table('ai_settings')->insert([
        'tenant_id' => $this->tenant,
        'model_overrides' => json_encode(['master_agent' => ['mistralai/mistral-large-4-0', 'anthropic/claude-haiku-5.5']]),
    ]);
    Http::fake([COMPLETIONS => Http::response(OpenRouterFake::completion('Добре.', model: 'mistralai/mistral-large-4-0'))]);

    $result = app(AgentGateway::class)->run(masterTurn($this));

    expect($result->models)->toBe(['mistralai/mistral-large-4-0', 'anthropic/claude-haiku-5.5'])
        ->and(OpenRouterFake::sent('chat/completions')->sole()['models'])->toBe(['mistralai/mistral-large-4-0', 'anthropic/claude-haiku-5.5']);
});

it('refuses to call OpenRouter without a key', function () {
    config(['ai.providers.openrouter.key' => null]);
    Http::fake();

    expect(fn () => app(AgentGateway::class)->run(masterTurn($this)))
        ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe(AiUnavailable::NOT_CONFIGURED));
    Http::assertNothingSent();
});
