<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Ai\MasterScenario;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Realtime\RecordingRealtimePublisher;

/*
 * П'ять фраз ТЗ на заглушці AI (AI_DRIVER=stub, задачі 1.5.5–1.5.6): у dev без ключа OpenRouter Android проходить їх
 * наскрізно — POST /agent/turns → розпізнавання (ai:stub-transcript) → інструменти читання й пропозиції агента майстра
 * за сценаріями resources/ai/stub-scenarios.json → turn.* і картка відповіді чи плану. Перевіряє, що сценарії заглушки
 * справді працюють з інструментами: дати й ref з підстановок розв'язуються, жоден виклик не дає помилки.
 */

beforeEach(function () {
    config(['ai.driver' => 'stub', 'ai.providers.openrouter.key' => null]);
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    Http::fake();
    $this->events = RecordingRealtimePublisher::bind();
    $this->s = MasterScenario::create();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
});

/**
 * Хід з текстом фрази й виклики інструментів: [назва, аргументи, результат].
 *
 * @return array{array<string, mixed>, list<array{string, array<string, mixed>, array<string, mixed>}>}
 */
function stubTurn(object $test, string $text): array
{
    app('auth')->forgetGuards();
    $id = $test->withToken($test->s['token'])->postJson('/api/v1/agent/turns', [
        'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_device', 'text' => $text,
    ])->assertStatus(202)->json('data.id');
    app('auth')->forgetGuards();
    $turn = $test->withToken($test->s['token'])->getJson("/api/v1/agent/turns/{$id}")->assertOk()->json('data');
    $calls = [];

    foreach (DB::connection('pgsql_migrator')->table('agent_steps')->where('turn_id', $id)->orderBy('seq')->get() as $step) {
        $results = json_decode($step->tool_results, true);

        foreach (json_decode($step->tool_calls, true) as $i => $call) {
            $calls[] = [$call['name'], $call['arguments'], $results[$i]['result'] ?? []];
        }
    }

    return [$turn, $calls];
}

it('walks through the five phrases of the spec with the read tools and the proposals', function (string $key, array $tools, ?string $answer, ?string $plan) {
    $phrase = json_decode((string) file_get_contents(resource_path('ai/stub-scenarios.json')), true)['transcripts'][$key];

    [$turn, $calls] = stubTurn($this, $phrase);
    $card = $turn['plan_id'] === null ? null : DB::connection('pgsql_migrator')->table('action_plans')->where('id', $turn['plan_id'])->value('card');

    expect($turn['status'])->toBe('completed')
        ->and($turn['transcript'])->toBe($phrase)
        ->and($turn['message'])->not->toBeEmpty()
        ->and(array_column($calls, 0))->toBe($tools)
        ->and(array_filter($calls, fn (array $call): bool => ($call[2]['ok'] ?? false) !== true))->toBe([])
        ->and($turn['answer']['title'] ?? null)->toBe($answer)
        ->and($card === null ? null : json_decode($card, true)['title'])->toBe($plan);
})->with([
    'schedule' => ['schedule', ['get_schedule', 'propose_schedule_override'], null, 'Розклад на пн, 7 грудня — пт, 11 грудня'],
    'free_slots' => ['free_slots', ['find_free_slots', 'find_free_slots'], 'Вт, 8 грудня, після 14:00', null],
    'book' => ['book', ['find_clients', 'get_client', 'check_slot', 'propose_booking'], null, 'Новий запис: нд, 6 грудня, 15:00'],
    'cancel_rebook' => ['cancel_rebook', ['get_appointments', 'find_clients', 'propose_cancel', 'propose_booking'], null, 'Заміна запису: пн, 7 грудня, 12:00'],
    // Спершу найближчий день із записами (тиждень від завтра), потім записи цього дня — їм і пишемо.
    'sick_day' => ['sick_day', ['get_appointments', 'get_appointments', 'propose_bulk_cancel', 'propose_day_off', 'draft_broadcast'], null, 'Пн, 7 грудня: скасувати 1 запис і закрити день'],
]);

it('resolves the refs and dates of the stub steps against the real data', function () {
    [, $book] = stubTurn($this, 'запиши Лену на пятнадцяту годину нігті');
    [, $rebook] = stubTurn($this, 'завтра на дванадцяту відміна - запиши іншу клієнту Надю, вона вже була вже була в нас');
    [$free, $slots] = stubTurn($this, 'який доступний час є на манікюр післязавтра після обіду?');

    expect($book[1][1]['client_ref'])->toBe($book[0][2]['candidates'][0]['c_ref'])
        ->and($book[1][2]['name'])->toBe('Олена Петренко')
        ->and($book[2][1])->toMatchArray(['date' => '2026-12-06', 'time' => '15:00'])
        // Неділя — вихідний: час вільний, але поза графіком.
        ->and($book[2][2])->toMatchArray(['free' => true, 'outside_hours' => true])
        ->and($rebook[0][2]['appointments'][0]['client']['name'])->toBe('Ірина Савчук')
        ->and(collect($rebook[1][2]['candidates'])->pluck('name')->all())->toBe(['Надія Коваль', 'Надія Шевчук'])
        // jsonb переставляє ключі об'єктів — порівнюємо без порядку ключів.
        ->and(array_column(array_column($slots, 2), 'service'))->toEqual([
            ['s_ref' => 's1', 'name' => 'Манікюр без покриття', 'duration_min' => 60],
            ['s_ref' => 's2', 'name' => 'Манікюр з покриттям', 'duration_min' => 90],
        ])
        ->and($free['answer']['blocks'][0]['slots'])->not->toBe([]);
});

it('takes the phrase from ai:stub-transcript for a voice command', function () {
    Storage::fake('voice');
    $this->artisan('ai:stub-transcript', ['--phrase' => 'sick_day'])->assertSuccessful();

    app('auth')->forgetGuards();
    $id = $this->withToken($this->s['token'])->post('/api/v1/agent/turns', [
        'client_turn_id' => (string) Str::uuid7(), 'input' => 'voice_server',
        'audio' => UploadedFile::fake()->createWithContent('command.m4a', (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a')),
    ], ['Accept' => 'application/json'])->assertStatus(202)->json('data.id');
    app('auth')->forgetGuards();
    $turn = $this->withToken($this->s['token'])->getJson("/api/v1/agent/turns/{$id}")->json('data');
    $types = array_map(fn (array $e): string => $e['type'], $this->events->summary());

    expect($turn['status'])->toBe('completed')
        ->and($turn['transcript'])->toBe('відміни всі мої записи на завтра, я захворіла')
        ->and($types)->toBe(['turn.accepted', 'turn.status', 'turn.transcript', 'turn.status', 'turn.status', 'turn.status', 'turn.status', 'turn.status', 'turn.status', 'turn.plan', 'turn.message', 'turn.completed'])
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('turn_id', $id)->pluck('provider')->unique()->all())->toBe(['stub']);

    Http::assertNothingSent();
    $this->artisan('ai:stub-transcript', ['--clear' => true])->assertSuccessful();
});

it('runs a turn of a phrase from the console and prints the tool calls and the card', function () {
    $slug = DB::connection('pgsql_migrator')->table('tenants')->where('id', $this->s['tenant'])->value('slug');

    $this->artisan('ai:master-turn', ['slug' => $slug, '--phrase' => 'free_slots'])
        ->expectsOutputToContain('Command: який доступний час є на манікюр післязавтра після обіду?')
        // Аргументи — з jsonb (ключі в порядку PostgreSQL).
        ->expectsOutputToContain('"service_refs":["s1"]')
        ->expectsOutputToContain('"service_refs":["s2"]} → ok')
        ->expectsOutputToContain('Card: Вт, 8 грудня, після 14:00')
        ->expectsOutputToContain('Message: Ось вільний час на манікюр післязавтра після обіду.')
        ->assertSuccessful();

    $this->artisan('ai:master-turn', ['slug' => $slug])->assertFailed();
    $this->artisan('ai:master-turn', ['slug' => 'no-such-tenant', 'text' => 'Що завтра?'])->assertFailed();
});
