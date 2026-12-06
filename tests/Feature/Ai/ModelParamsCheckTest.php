<?php

use App\Modules\Ai\Events\ModelParamsMismatched;
use App\Modules\Ai\Support\CatalogSnapshot;
use App\Modules\Notifications\Jobs\AlertSystemOwnerAboutAi;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;

/*
 * ai:check-model-params (задача 1.5.2, арх. 8.2, 8.4): падає, якщо модель ролі чи її fallback не має доступного ZDR-ендпоінта
 * з усіма надсиланими параметрами (з «лише ZDR» — без Safety Retention), і стежить, щоб сімейства охоронця й клієнтського
 * агента не перетиналися. У CI — на знімку каталогу без БД, на продакшні — на живому ai_models з алертом.
 */

/**
 * Знімок із заміненими ZDR-ендпоінтами моделей (модель => ендпоінти) у тимчасовому файлі.
 *
 * @param  array<string, list<array<string, mixed>>>  $endpoints
 */
function snapshotWith(array $endpoints): string
{
    $data = json_decode((string) file_get_contents(config()->string('ai.catalog_snapshot')), true);

    foreach ($data['models'] as &$model) {
        if (array_key_exists($model['model_id'], $endpoints)) {
            $model['zdr_endpoints'] = $endpoints[$model['model_id']];
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'snapshot');
    file_put_contents($path, json_encode($data));

    return $path;
}

function endpoint(array $parameters, bool $safetyRetention = false, string $tag = 'azure'): array
{
    return ['provider' => 'X', 'tag' => $tag, 'supported_parameters' => $parameters, 'price_prompt' => '0.0000001', 'price_completion' => '0.0000005', 'context_length' => 100000, 'safety_retention' => $safetyRetention];
}

it('passes on the committed catalog snapshot, as CI runs it', function () {
    $this->artisan('ai:check-model-params', ['--snapshot' => true])
        ->expectsOutputToContain('master_agent: anthropic/claude-haiku-5.5, mistralai/mistral-large-4-0 → tools, tool_choice, max_tokens, reasoning')
        ->expectsOutputToContain('guard_s1: openai/gpt-6-luna, google/gemma-4-31b-it → response_format, structured_outputs, max_completion_tokens, seed')
        ->expectsOutputToContain('STT deepgram/nova-3 → response_format, diarize, keyterms')
        ->expectsOutputToContain('Параметри моделей у порядку')
        ->assertSuccessful();
});

it('covers every model of config/ai.php in the snapshot', function () {
    $catalog = CatalogSnapshot::read(config()->string('ai.catalog_snapshot'));

    foreach (CatalogSnapshot::configuredModels() as $model) {
        expect($catalog->model($model))->not->toBeNull("{$model} is missing from the snapshot");
    }
});

it('fails when a fallback has no endpoint with all the parameters of the role', function () {
    // Mistral Large 4 без reasoning і tool_choice: reasoning — бажаний (його просто не надсилаємо), tool_choice — обов'язковий.
    $path = snapshotWith(['mistralai/mistral-large-4-0' => [endpoint(['tools', 'max_tokens', 'reasoning'], tag: 'mistral/zdr')]]);

    $this->artisan('ai:check-model-params', ['--snapshot' => $path])
        ->expectsOutputToContain('master_agent: mistralai/mistral-large-4-0: жоден доступний ZDR-ендпоінт не підтримує разом: tool_choice')
        ->expectsOutputToContain('client_agent: mistralai/mistral-large-4-0')
        ->assertFailed();
});

it('drops an optional parameter that one model of the chain lacks instead of failing', function () {
    $path = snapshotWith(['mistralai/mistral-large-4-0' => [endpoint(['tools', 'tool_choice', 'max_tokens'], tag: 'mistral/zdr')]]);

    $this->artisan('ai:check-model-params', ['--snapshot' => $path])
        ->expectsOutputToContain('master_agent: anthropic/claude-haiku-5.5, mistralai/mistral-large-4-0 → tools, tool_choice, max_tokens')
        ->assertSuccessful();
});

it('fails when the models of a chain share no output limit parameter', function () {
    // Як gpt-6-luna з «лише ZDR»: лишається тільки Azure без max_tokens, а Haiku не знає max_completion_tokens.
    config(['ai.roles.master_agent.models' => ['anthropic/claude-haiku-5.5', 'openai/gpt-6-luna']]);

    $this->artisan('ai:check-model-params', ['--snapshot' => true])
        ->expectsOutputToContain('master_agent: для anthropic/claude-haiku-5.5, openai/gpt-6-luna немає спільного обмеження виходу')
        ->assertFailed();
});

it('does not count endpoints with Safety Retention while the account is ZDR only', function () {
    $path = snapshotWith(['google/gemma-4-31b-it' => [endpoint(['response_format', 'structured_outputs', 'max_completion_tokens', 'seed'], safetyRetention: true, tag: 'google-vertex/global')]]);

    $this->artisan('ai:check-model-params', ['--snapshot' => $path])
        ->expectsOutputToContain('guard_s1: google/gemma-4-31b-it: усі ZDR-ендпоінти з Safety Retention')
        ->assertFailed();

    config(['ai.openrouter.allow_safety_retention' => true]);

    $this->artisan('ai:check-model-params', ['--snapshot' => $path])->assertSuccessful();
});

it('fails on an unknown model and on an STT model without a ZDR endpoint', function () {
    config(['ai.roles.client_agent.models' => ['anthropic/claude-haiku-5.5', 'vendor/no-such-model']]);
    $path = snapshotWith(['deepgram/nova-3' => []]);

    $this->artisan('ai:check-model-params', ['--snapshot' => $path])
        ->expectsOutputToContain('client_agent: vendor/no-such-model: немає в каталозі OpenRouter')
        ->expectsOutputToContain('stt: deepgram/nova-3: немає жодного ZDR-ендпоінта')
        ->assertFailed();
});

it('keeps the families of the guard and the client agent disjoint', function () {
    config(['ai.roles.guard_s2.models' => ['openai/gpt-6.1-terra', 'mistralai/mistral-large-4-0']]);

    $this->artisan('ai:check-model-params', ['--snapshot' => true])
        ->expectsOutputToContain('сімейства охоронця й клієнтського агента перетинаються (mistralai)')
        ->assertFailed();
});

it('checks the model overrides of tenants on the live catalog and alerts the system owner', function () {
    OpenRouterFake::catalog();
    $tenant = MasterApi::member('owner')['tenant'];
    DB::connection('pgsql_migrator')->table('ai_settings')->insert([
        'tenant_id' => $tenant,
        'model_overrides' => json_encode([
            'client_agent' => ['anthropic/claude-haiku-5.5', 'openai/gpt-6-luna'],
            'guard_s1' => 'not-a-list',
            'unknown_role' => ['anthropic/claude-haiku-5.5'],
        ]),
    ]);
    Event::fake([ModelParamsMismatched::class]);

    $this->artisan('ai:check-model-params', ['--alert' => true])
        ->expectsOutputToContain('master_agent: anthropic/claude-haiku-5.5, mistralai/mistral-large-4-0 → tools, tool_choice, max_tokens, reasoning')
        ->expectsOutputToContain("перевизначення тенанта {$tenant}, client_agent: для anthropic/claude-haiku-5.5, openai/gpt-6-luna немає спільного обмеження виходу")
        ->expectsOutputToContain("перевизначення тенанта {$tenant}: некоректне перевизначення ролі guard_s1")
        ->expectsOutputToContain("перевизначення тенанта {$tenant}: некоректне перевизначення ролі unknown_role")
        ->expectsOutputToContain("перевизначення тенанта {$tenant}: сімейства охоронця й клієнтського агента перетинаються (openai)")
        ->assertFailed();

    Event::assertDispatched(ModelParamsMismatched::class, fn (ModelParamsMismatched $event) => count($event->problems) === 4);
});

it('dispatches the owner alert job for the mismatch', function () {
    Bus::fake([AlertSystemOwnerAboutAi::class]);
    config(['ai.roles.client_agent.models' => ['vendor/no-such-model']]);

    $this->artisan('ai:check-model-params', ['--snapshot' => true, '--alert' => true])->assertFailed();

    Bus::assertDispatched(AlertSystemOwnerAboutAi::class, fn (AlertSystemOwnerAboutAi $job) => $job->key === 'model_params'
        && str_contains((string) $job->params['problems'], 'vendor/no-such-model'));
});

it('does not alert without --alert', function () {
    Event::fake([ModelParamsMismatched::class]);
    config(['ai.roles.client_agent.models' => ['vendor/no-such-model']]);

    $this->artisan('ai:check-model-params', ['--snapshot' => true])->assertFailed();

    Event::assertNotDispatched(ModelParamsMismatched::class);
});
