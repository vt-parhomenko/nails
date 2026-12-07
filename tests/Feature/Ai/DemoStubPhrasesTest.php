<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;

/*
 * П'ять фраз ТЗ на заглушці AI на dev-демо-кабінеті (demo:seed --appointments, сервіс setup dev-стека): Android у dev
 * проходить їх саме тут (передача 1.6.2/1.6.3), а не на кабінеті MasterScenario з тестів. Кабінет засіяно в довільний
 * момент, фрази кажуть через кілька днів — у вихідний, увечері, коли засіяні записи вже минули.
 */

beforeEach(function () {
    config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    Http::fake();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * Хід фрази від власниці демо-кабінету: [хід, виклики інструментів [назва, результат], картка плану].
 *
 * @return array{array<string, mixed>, list<array{string, array<string, mixed>}>, array<string, mixed>|null}
 */
function demoStubTurn(object $test, string $token, string $text): array
{
    app('auth')->forgetGuards();
    $id = $test->withToken($token)->postJson('/api/v1/agent/turns', [
        'client_turn_id' => (string) Str::uuid7(), 'input' => 'text', 'text' => $text,
    ])->assertStatus(202)->json('data.id');
    app('auth')->forgetGuards();
    $turn = $test->withToken($token)->getJson("/api/v1/agent/turns/{$id}")->assertOk()->json('data');
    // Ескалація на сильнішу модель — ознака невалідних пропозицій (у відповіді API її немає).
    $turn['escalated'] = (bool) DB::connection('pgsql_migrator')->table('agent_turns')->where('id', $id)->value('escalated');
    $calls = [];

    foreach (DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $id)->orderBy('seq')->get() as $step) {
        $results = json_decode((string) $step->tool_results, true) ?? [];

        foreach (json_decode((string) $step->tool_calls, true) ?? [] as $i => $call) {
            $calls[] = [$call['name'], $results[$i]['result'] ?? []];
        }
    }

    $card = $turn['plan_id'] === null ? null : DB::connection('pgsql_migrator')->table('action_plans')->where('id', $turn['plan_id'])->value('card');

    return [$turn, $calls, $card === null ? null : json_decode((string) $card, true)];
}

function demoOwnerToken(): string
{
    $db = DB::connection('pgsql_migrator');
    $tenant = (string) $db->table('tenants')->where('slug', 'demo')->value('id');
    $user = (string) $db->table('tenant_memberships')->where('tenant_id', $tenant)->where('role', 'owner')->value('user_id');

    return MasterApi::token($user, $tenant);
}

it('gives a card for each of the five phrases of the spec on the demo cabinet', function (array $seeded, string $saidAt, string $key, string $card) {
    // Кожен підйом dev-стека (сервіс setup) запускає demo:seed --appointments.
    foreach ($seeded as $at) {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($at, 'Europe/Kyiv'));
        $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])->assertSuccessful();
    }

    CarbonImmutable::setTestNow(CarbonImmutable::parse($saidAt, 'Europe/Kyiv'));
    $phrase = json_decode((string) file_get_contents(resource_path('ai/stub-scenarios.json')), true)['transcripts'][$key];

    [$turn, $calls, $plan] = demoStubTurn($this, demoOwnerToken(), $phrase);

    expect($turn['status'])->toBe('completed')
        ->and($turn['escalated'])->toBeFalse()
        ->and(array_values(array_filter($calls, fn (array $call): bool => ($call[1]['ok'] ?? false) !== true)))->toBe([])
        ->and($card === 'answer' ? $turn['answer'] : $plan)->not->toBeNull()
        ->and($card === 'answer' ? $turn['plan_id'] : $turn['answer'])->toBeNull();

    if ($plan !== null) {
        expect($plan['actions']['confirm_enabled'])->toBeTrue();
    }
})->with([
    // Понеділок 9:00: засіяно сьогодні, кажуть одразу.
    'monday morning' => [['2026-12-07 09:00'], '2026-12-07 09:05'],
    // Засіяно в понеділок, стек підняли знову в середу зранку: записи середи ще попереду, четвер і п'ятницю доповнено.
    'wednesday morning after a restart' => [['2026-12-07 09:00', '2026-12-09 08:00'], '2026-12-09 08:30'],
    // Те саме в четвер увечері: 15:00 сьогодні минуло — «запиши на 15:00» означає завтра.
    'thursday evening after a restart' => [['2026-12-07 09:00', '2026-12-10 19:00'], '2026-12-10 19:30'],
    // П'ятниця вдень: завтра субота — вихідний демо-графіка, найближчий день із записами — понеділок.
    'friday afternoon' => [['2026-12-11 13:00'], '2026-12-11 13:10'],
    // Неділя: сьогодні вихідний, засіяні записи — з понеділка.
    'sunday' => [['2026-12-13 11:00'], '2026-12-13 11:05'],
])->with([
    'schedule' => ['schedule', 'plan'],
    'free_slots' => ['free_slots', 'answer'],
    'book' => ['book', 'plan'],
    'cancel_rebook' => ['cancel_rebook', 'plan'],
    'sick_day' => ['sick_day', 'plan'],
]);

it('answers without a card and without escalation when the cabinet has no data for the phrase', function (string $key, string $tools) {
    // Засіяно в понеділок, стек відтоді не перезапускали: у четвер увечері записів попереду вже немає.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-07 09:00', 'Europe/Kyiv'));
    $this->artisan('demo:seed', ['--owner-phone' => '+380501234567', '--appointments' => true])->assertSuccessful();
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 19:30', 'Europe/Kyiv'));
    $scenarios = json_decode((string) file_get_contents(resource_path('ai/stub-scenarios.json')), true);
    $rule = collect($scenarios['agent'])->first(fn (array $rule): bool => preg_match('~'.$rule['match'].'~iu', $scenarios['transcripts'][$key]) === 1);

    [$turn, $calls, $plan] = demoStubTurn($this, demoOwnerToken(), $scenarios['transcripts'][$key]);

    expect($turn['status'])->toBe('completed')
        ->and($turn['escalated'])->toBeFalse()
        ->and($plan)->toBeNull()
        // Жодного виклику з невалідними аргументами (unknown_ref), лише читання, що нічого не знайшло.
        ->and(implode(',', array_column($calls, 0)))->toBe($tools)
        ->and(array_values(array_filter($calls, fn (array $call): bool => ($call[1]['ok'] ?? false) !== true)))->toBe([])
        // Не «перевірте картку», коли картки немає.
        ->and($turn['message'])->toBe($rule['no_data_text']);
})->with([
    'cancel_rebook' => ['cancel_rebook', 'get_appointments,find_clients'],
    'sick_day' => ['sick_day', 'get_appointments'],
]);
