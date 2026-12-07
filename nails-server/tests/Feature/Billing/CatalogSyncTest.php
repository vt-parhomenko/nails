<?php

use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\Billing\Credits;

/*
 * Довідники обліку (арх. 8.2, 8.9, задача 1.5.1): openrouter:sync-models (каталог OpenRouter → ai_models), fx:sync-nbu
 * (курс НБУ → fx_rates) і оцінка найгіршого випадку з них. Відповіді — скорочені справжні відповіді API від 06.12.2026.
 */

const OPENROUTER = 'https://openrouter.ai/api/v1';

/** @return array<string, mixed> */
function openRouterModels(int $extra = 25): array
{
    $models = [
        [
            'id' => 'anthropic/claude-haiku-5.5', 'name' => 'Anthropic: Claude Haiku 5.5', 'context_length' => 1_000_000,
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000005', 'input_cache_read' => '0.00000001', 'web_search' => '0.01',
                'overrides' => [['min_prompt_tokens' => 100_000, 'prompt' => '0.0000005', 'completion' => '0.0000025']]],
            'supported_parameters' => ['max_tokens', 'reasoning', 'response_format', 'tools', 'tool_choice', 'temperature'],
        ],
        [
            'id' => 'openai/gpt-6-luna', 'name' => 'OpenAI: GPT-6 Luna', 'context_length' => 1_050_000,
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000005'],
            'supported_parameters' => ['max_tokens', 'seed', 'structured_outputs'],
        ],
        ['id' => 'openrouter/auto', 'name' => 'Auto Router', 'pricing' => ['prompt' => '-1', 'completion' => '-1'], 'supported_parameters' => []],
    ];

    foreach (range(1, $extra) as $i) {
        $models[] = ['id' => "vendor/model-{$i}", 'name' => "Model {$i}", 'pricing' => ['prompt' => '0.000001', 'completion' => '0.000002'], 'supported_parameters' => ['max_tokens']];
    }

    return ['data' => $models];
}

/** @return array<string, mixed> */
function openRouterStt(): array
{
    return ['data' => [
        ['id' => 'elevenlabs/scribe-v2', 'name' => 'ElevenLabs: Scribe v2', 'output_modalities' => [['type' => 'transcription', 'supported_parameters' => [
            'response_format' => ['type' => 'enum'], 'timestamp_granularities' => ['type' => 'array'], 'keyterms' => ['type' => 'array', 'max_items' => 1000],
        ]]], 'endpoints' => [['provider_name' => 'ElevenLabs', 'provider_slug' => 'elevenlabs', 'output_modalities' => [['type' => 'transcription', 'supported_parameters' => [
            'response_format' => ['type' => 'enum'], 'keyterms' => ['type' => 'array', 'max_items' => 1000],
        ]]]]]],
        ['id' => 'deepgram/nova-3', 'name' => 'Deepgram: Nova-3', 'output_modalities' => [['type' => 'transcription', 'supported_parameters' => ['keyterms' => []]]]],
    ]];
}

/** @return array<string, mixed> */
function openRouterZdr(): array
{
    return ['data' => [
        ['model_id' => 'anthropic/claude-haiku-5.5', 'provider_name' => 'Google', 'tag' => 'google-vertex/global', 'context_length' => 1_000_000, 'safety_retention' => false,
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000005'], 'supported_parameters' => ['max_tokens', 'reasoning', 'tools', 'tool_choice', 'response_format']],
        ['model_id' => 'anthropic/claude-haiku-5.5', 'provider_name' => 'Amazon Bedrock', 'tag' => 'amazon-bedrock',
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000005'], 'supported_parameters' => ['max_tokens', 'tools']],
        ['model_id' => 'openai/gpt-6-luna', 'provider_name' => 'OpenAI', 'tag' => 'openai', 'safety_retention' => true,
            'pricing' => ['prompt' => '0.0000001', 'completion' => '0.0000005'], 'supported_parameters' => ['max_tokens', 'seed']],
        ['model_id' => 'openai/gpt-6-luna', 'provider_name' => 'OpenAI', 'tag' => 'openai/fast',
            'pricing' => ['prompt' => '0.0000002', 'completion' => '0.000001'], 'supported_parameters' => ['max_tokens', 'seed']],
        ['model_id' => 'elevenlabs/scribe-v2', 'provider_name' => 'ElevenLabs', 'tag' => 'elevenlabs',
            'pricing' => ['prompt' => '0.0000611111111111', 'completion' => '0'], 'supported_parameters' => null],
        ['model_id' => 'unknown/not-in-catalog', 'provider_name' => 'X', 'tag' => 'x', 'pricing' => ['prompt' => '1']],
    ]];
}

function fakeOpenRouter(?array $models = null): void
{
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
    Http::fake([
        OPENROUTER.'/models' => Http::response($models ?? openRouterModels()),
        OPENROUTER.'/audio/transcriptions/models' => Http::response(openRouterStt()),
        OPENROUTER.'/endpoints/zdr' => Http::response(openRouterZdr()),
    ]);
}

afterEach(fn () => CarbonImmutable::setTestNow());

it('syncs LLM and STT models with prices, parameters and ZDR endpoints', function () {
    fakeOpenRouter();

    $this->artisan('openrouter:sync-models')->expectsOutputToContain('30 models, 30 new')->assertSuccessful();

    $catalog = app(ModelCatalog::class);
    $haiku = $catalog->model('anthropic/claude-haiku-5.5');
    $scribe = $catalog->model('elevenlabs/scribe-v2');

    expect($haiku->kind->value)->toBe('llm')
        ->and($haiku->pricePrompt)->toBe('0.0000001')
        ->and($haiku->priceCompletion)->toBe('0.0000005')
        ->and($haiku->priceCacheRead)->toBe('0.00000001')
        ->and($haiku->contextLength)->toBe(1_000_000)
        ->and($haiku->supportedParameters)->toContain('temperature', 'tools')
        ->and($haiku->zdr())->toBeTrue()
        ->and(array_column($haiku->zdrEndpoints, 'tag'))->toBe(['google-vertex/global', 'amazon-bedrock'])
        // На ZDR-ендпоінтах Haiku temperature немає (арх. 8.2): саме з цього 1.5.2 будує параметри запиту.
        ->and($haiku->zdrEndpoints[0]['supported_parameters'])->not->toContain('temperature')
        ->and($haiku->pricing['overrides'][0]['min_prompt_tokens'])->toBe(100_000)
        // 1.5.2: Safety Retention ендпоінта (немає поля — вважаємо, що є) і параметри STT-ендпоінта з каталогу STT за тегом.
        ->and(array_column($haiku->zdrEndpoints, 'safety_retention'))->toBe([false, true])
        ->and(array_column($haiku->routableEndpoints(false), 'tag'))->toBe(['google-vertex/global'])
        ->and(array_column($catalog->model('openai/gpt-6-luna')->routableEndpoints(false), 'tag'))->toBe([])
        ->and(array_column($catalog->model('openai/gpt-6-luna')->routableEndpoints(true), 'tag'))->toBe(['openai', 'openai/fast'])
        ->and($scribe->zdrEndpoints[0]['supported_parameters'])->toBe(['response_format', 'keyterms'])
        ->and($scribe->kind->value)->toBe('stt')
        ->and($scribe->priceAudioSecond)->toBe('0.0000611111111111')
        ->and($scribe->supportedParameters)->toBe(['response_format', 'timestamp_granularities', 'keyterms'])
        // Nova-3 без ZDR-ендпоінта в знімку: модель є, ціни немає.
        ->and($catalog->model('deepgram/nova-3')->priceAudioSecond)->toBeNull()
        ->and($catalog->model('openrouter/auto')->pricePrompt)->toBeNull()
        ->and($catalog->model('unknown/not-in-catalog'))->toBeNull();
});

it('changes only what changed and unlists models that left the catalog', function () {
    fakeOpenRouter();
    $this->artisan('openrouter:sync-models')->assertSuccessful();
    $syncedBefore = DB::connection('pgsql_migrator')->table('ai_models')->where('model_id', 'openai/gpt-6-luna')->value('synced_at');

    $models = openRouterModels();
    $models['data'][1]['pricing']['completion'] = '0.0000006';
    array_pop($models['data']);
    fakeOpenRouter($models);
    CarbonImmutable::setTestNow(CarbonImmutable::now()->addDay());

    $this->artisan('openrouter:sync-models')->expectsOutputToContain('29 models, 0 new, 1 changed, 1 no longer listed')->assertSuccessful();

    expect(app(ModelCatalog::class)->model('openai/gpt-6-luna')->priceCompletion)->toBe('0.0000006')
        ->and(app(ModelCatalog::class)->model('vendor/model-25'))->toBeNull()
        ->and(DB::connection('pgsql_migrator')->table('ai_models')->where('model_id', 'vendor/model-25')->value('listed'))->toBeFalse()
        ->and(DB::connection('pgsql_migrator')->table('ai_models')->where('model_id', 'openai/gpt-6-luna')->value('synced_at'))->not->toBe($syncedBefore);
});

it('leaves ai_models as is when OpenRouter fails or returns a suspiciously small catalog', function () {
    fakeOpenRouter();
    $this->artisan('openrouter:sync-models')->assertSuccessful();

    fakeOpenRouter(openRouterModels(extra: 2));
    $this->artisan('openrouter:sync-models')->expectsOutputToContain('only 4 priced models')->assertFailed();

    Http::swap(new HttpFactory);
    Http::fake([OPENROUTER.'/*' => Http::response('Bad Gateway', 502)]);
    $this->artisan('openrouter:sync-models')->assertFailed();

    expect(DB::connection('pgsql_migrator')->table('ai_models')->where('listed', true)->count())->toBe(30);
});

it('estimates the worst case of an LLM chain, a long prompt and an STT call from the catalog', function () {
    fakeOpenRouter();
    $this->artisan('openrouter:sync-models')->assertSuccessful();
    $estimate = app(CostEstimator::class);

    // Haiku: 2 000 × $0.10/M + 1 024 × $0.50/M = $0.000712; Luna (найдорожчий ZDR — openai/fast): 2 000 × $0.20/M + 1 024 × $1/M = $0.001424.
    expect($estimate->llm(['anthropic/claude-haiku-5.5'], 2_000, 1_024))->toBe(712)
        ->and($estimate->llm(['anthropic/claude-haiku-5.5', 'openai/gpt-6-luna'], 2_000, 1_024))->toBe(1_424)
        // Довгий запит Haiku — ціни override: 120 000 × $0.50/M + 1 000 × $2.50/M = $0.0625.
        ->and($estimate->llm(['anthropic/claude-haiku-5.5'], 120_000, 1_000))->toBe(62_500)
        // Scribe: 10,5 с × $0.0000611111111111/с = $0.000641666… → угору.
        ->and($estimate->stt('elevenlabs/scribe-v2', 10_500))->toBe(642)
        ->and(fn () => $estimate->llm(['openrouter/auto'], 1, 1))->toThrow(UsageCostUnknown::class)
        ->and(fn () => $estimate->llm(['nobody/nothing'], 1, 1))->toThrow(UsageCostUnknown::class)
        ->and(fn () => $estimate->stt('deepgram/nova-3', 1_000))->toThrow(UsageCostUnknown::class)
        ->and(fn () => $estimate->stt('anthropic/claude-haiku-5.5', 1_000))->toThrow(UsageCostUnknown::class);
});

it('estimates SMS from the current provider price in hryvnias', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    Credits::rate('2026-12-15', '41.25');
    DB::connection('pgsql_migrator')->table('provider_prices')->insert([
        ['provider' => 'turbosms', 'unit' => 'sms_segment', 'price' => '0.80', 'currency' => 'UAH', 'valid_from' => '2026-01-01 00:00:00+00'],
        ['provider' => 'turbosms', 'unit' => 'sms_segment', 'price' => '0.825', 'currency' => 'UAH', 'valid_from' => '2026-12-01 00:00:00+00'],
        ['provider' => 'turbosms', 'unit' => 'sms_segment', 'price' => '9', 'currency' => 'UAH', 'valid_from' => '2027-01-01 00:00:00+00'],
    ]);

    // 2 сегменти × 0.825 ₴ / 41.25 = $0.04.
    expect(app(CostEstimator::class)->sms('turbosms', 2, CarbonImmutable::now()))->toBe(40_000)
        ->and(fn () => app(CostEstimator::class)->sms('other', 1, CarbonImmutable::now()))->toThrow(UsageCostUnknown::class);
});

it('stores the NBU rate for today and tomorrow', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 16:30', 'Europe/Kyiv'));
    Http::preventStrayRequests();
    Http::fake([
        'bank.gov.ua/*date=20261206*' => Http::response([['r030' => 840, 'txt' => 'Долар США', 'rate' => 45.0921, 'cc' => 'USD', 'exchangedate' => '06.12.2026']]),
        'bank.gov.ua/*date=20261207*' => Http::response([['r030' => 840, 'txt' => 'Долар США', 'rate' => 45.1116, 'cc' => 'USD', 'exchangedate' => '07.12.2026', 'special' => 'N']]),
    ]);

    $this->artisan('fx:sync-nbu')->expectsOutputToContain('USD/UAH 2026-12-07: 45.1116')->assertSuccessful();
    $this->artisan('fx:sync-nbu')->expectsOutputToContain('(unchanged)')->assertSuccessful();

    expect(DB::connection('pgsql_migrator')->table('fx_rates')->orderBy('date')->pluck('rate', 'date')->all())
        ->toBe(['2026-12-06' => '45.092100', '2026-12-07' => '45.111600']);
});

it('waits for the rate of tomorrow and fails only without any rate for today', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 10:00', 'Europe/Kyiv'));
    Http::preventStrayRequests();
    Http::fake([
        'bank.gov.ua/*date=20261206*' => Http::response([]),
        'bank.gov.ua/*date=20261207*' => Http::response([]),
    ]);

    $this->artisan('fx:sync-nbu')->expectsOutputToContain('no NBU rate yet')->assertFailed();

    Credits::rate('2026-12-05', '45');
    $this->artisan('fx:sync-nbu')->assertSuccessful();
});

it('refuses a malformed NBU answer', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-06 16:30', 'Europe/Kyiv'));
    Http::preventStrayRequests();
    Http::fake(['bank.gov.ua/*' => Http::response([['cc' => 'USD', 'exchangedate' => '06.12.2026', 'rate' => -1]])]);

    $this->artisan('fx:sync-nbu', ['--date' => '2026-12-06'])->expectsOutputToContain('invalid USD rate')->assertFailed();
    $this->artisan('fx:sync-nbu', ['--date' => '06.12.2026'])->assertExitCode(2);

    expect(DB::connection('pgsql_migrator')->table('fx_rates')->count())->toBe(0);
});
