<?php

use App\Modules\Ai\Contracts\AgentGateway;
use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\AgentRequest;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Exceptions\AiUnavailable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Ai\FindSlotsTool;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Заглушка AI для dev без ключа (задача 1.5.2): AI_DRIVER=stub — детерміновані відповіді й стенограми зі сценаріїв
 * resources/ai/stub-scenarios.json, без мережі, але через той самий облік (CostMeter, ціни знімка каталогу), бюджет і
 * ai_payloads, щоб Android проходив сценарії. Лише APP_ENV local і testing.
 */

beforeEach(function () {
    config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    Http::fake();
    $this->tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($this->tenant);
});

it('answers a scenario with a tool step and a text step without calling OpenRouter', function () {
    $tool = new FindSlotsTool;
    $request = new AgentRequest($this->tenant, AiRole::MasterAgent, 'Інструкції', 'Що вільне на післязавтра після обіду?', tools: [$tool]);

    $first = app(AgentGateway::class)->run($request);
    $second = app(AgentGateway::class)->run($request);

    expect($first->text)->toBe('Заглушка: вільний час знайдено інструментом find_slots.')
        ->and($first->stopReason)->toBe(StopReason::Completed)
        ->and($first->steps)->toHaveCount(2)
        ->and($first->steps[0]->toolCalls[0]['name'])->toBe('find_slots')
        ->and($first->steps[0]->generationId)->toStartWith('stub-')
        ->and($first->costMicros)->toBeGreaterThan(0)
        ->and($tool->calls)->toBe([['date' => '+2d', 'part_of_day' => 'afternoon'], ['date' => '+2d', 'part_of_day' => 'afternoon']])
        ->and($second->text)->toBe($first->text)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->pluck('provider')->unique()->all())->toBe(['stub'])
        ->and(DB::connection('pgsql_migrator')->table('ai_payloads')->where('tenant_id', $this->tenant)->count())->toBe(4);

    Http::assertNothingSent();
});

it('answers other phrases with the default text and a guard with the structured verdict', function () {
    $text = app(AgentGateway::class)->run(new AgentRequest($this->tenant, AiRole::MasterAgent, 'Інструкції', 'Подай пилочку'));
    $guard = app(AgentGateway::class)->run(new AgentRequest($this->tenant, AiRole::GuardS1, 'Охоронець', 'Привіт', schema: fn (JsonSchema $s): array => [
        'verdict' => $s->string()->required(),
    ]));

    expect($text->text)->toContain('заглушки AI')
        ->and($guard->structured)->toMatchArray(['verdict' => 'benign']);
});

it('transcribes any audio into the scenario text', function () {
    config(['ai.stub.transcript' => 'Постав мені обід завтра з першої до другої']);

    $transcript = app(SttGateway::class)->transcribe(new SttRequest($this->tenant, str_repeat('a', 16_000), 'audio/mp4', 4_000, ['обід']));

    expect($transcript->text)->toBe('Постав мені обід завтра з першої до другої')
        ->and($transcript->model)->toBe('elevenlabs/scribe-v2')
        ->and($transcript->words)->toHaveCount(8)
        ->and($transcript->costMicros)->toBe(245)
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->value('kind'))->toBe('stt');

    Http::assertNothingSent();
});

it('lets the dev pick what the speech recognition stub returns, including the five phrases of the spec', function () {
    config(['ai.stub.transcript' => 'Стенограма зі змінної оточення']);
    $transcribe = fn (): string => app(SttGateway::class)->transcribe(new SttRequest($this->tenant, str_repeat('a', 16_000), 'audio/mp4', 4_000))->text;

    $this->artisan('ai:stub-transcript', ['--phrase' => 'book'])
        ->expectsOutputToContain('запиши Лену на пятнадцяту годину нігті')
        ->assertSuccessful();
    expect($transcribe())->toBe('запиши Лену на пятнадцяту годину нігті');

    $this->artisan('ai:stub-transcript', ['text' => 'постав мені обід завтра з часу до двох'])->assertSuccessful();
    expect($transcribe())->toBe('постав мені обід завтра з часу до двох');

    $this->artisan('ai:stub-transcript', ['--phrase' => 'nothing'])->expectsOutputToContain('sick_day')->assertFailed();
    $this->artisan('ai:stub-transcript', ['--clear' => true])->assertSuccessful();
    expect($transcribe())->toBe('Стенограма зі змінної оточення');

    app()->detectEnvironment(fn () => 'production');

    try {
        $this->artisan('ai:stub-transcript', ['--phrase' => 'book'])->assertFailed();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }

    Http::assertNothingSent();
});

it('never runs outside local and testing', function () {
    app()->detectEnvironment(fn () => 'production');

    try {
        expect(fn () => app(AgentGateway::class)->run(new AgentRequest($this->tenant, AiRole::MasterAgent, 'x', 'y')))
            ->toThrow(fn (AiUnavailable $e) => expect($e->reason)->toBe(AiUnavailable::NOT_CONFIGURED));
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

it('makes a smoke call through the gateway for a tenant slug', function () {
    $slug = DB::connection('pgsql_migrator')->table('tenants')->where('id', $this->tenant)->value('slug');

    $this->artisan('ai:smoke', ['slug' => $slug, '--prompt' => 'Що вільне на завтра?'])
        ->expectsOutputToContain('Agent: Це відповідь заглушки AI')
        ->expectsOutputToContain('step 1: anthropic/claude-haiku-5.5 via Stub')
        ->assertSuccessful();

    $this->artisan('ai:smoke', ['slug' => 'no-such-tenant'])->assertFailed();
});
