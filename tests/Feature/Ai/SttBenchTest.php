<?php

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Schema\Seed;

/*
 * Інструмент бенчу STT (ai:stt-bench, задача 1.5.3 — підготовка до 1.5.4; арх. 8.10): набір фраз замовника
 * (phrases.jsonl + аудіо + vocabulary.txt, docs/stt-bench.md) з перевіркою й заготовками; варіанти модель × словник ×
 * мова без повторів (Nova-3: 100 і 500 → 100); той самий запит, що в роботі, ключем bench; помилки сутностей, WER/CER,
 * затримка, вартість і стеля прогону; звіти JSON і Markdown. OpenRouter — фейковий транспорт за документацією.
 */

beforeEach(function () {
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    config(['ai.providers.openrouter-bench.key' => 'sk-or-bench-test', 'ai.providers.openrouter.key' => null]);
    $this->dataset = storage_path('framework/testing/stt-bench-'.Str::lower(Str::random(8)));
    File::ensureDirectoryExists($this->dataset.'/audio');
    $audio = (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a');
    file_put_contents($this->dataset.'/audio/lena.m4a', $audio);
    file_put_contents($this->dataset.'/audio/sick.m4a', $audio);
    benchPhrases($this, [
        ['id' => 'lena', 'audio' => 'audio/lena.m4a', 'text' => 'запиши Лену на пятнадцяту годину нігті', 'entities' => [
            ['type' => 'name', 'text' => 'Лену', 'accept' => ['Олену']],
            ['type' => 'time', 'text' => 'пятнадцяту', 'accept' => ['15', "п'ятнадцяту"]],
            ['type' => 'service', 'text' => 'нігті'],
        ], 'tags' => ['tz']],
        ['id' => 'sick', 'audio' => 'audio/sick.m4a', 'text' => 'відміни всі мої записи на завтра', 'entities' => [
            ['type' => 'action', 'text' => 'відміни', 'accept' => ['скасуй']],
            ['type' => 'date', 'text' => 'завтра'],
        ]],
    ]);
    file_put_contents($this->dataset.'/vocabulary.txt', "# словник тенанта\n".implode("\n", array_map(fn (int $i): string => "Клієнтка {$i}", range(1, 150)))."\n");
});

afterEach(fn () => File::deleteDirectory($this->dataset));

/**
 * @param  list<array<string, mixed>>  $rows
 */
function benchPhrases(object $test, array $rows): void
{
    file_put_contents($test->dataset.'/phrases.jsonl', implode("\n", array_map(fn (array $row): string => (string) json_encode($row, JSON_UNESCAPED_UNICODE), $rows))."\n");
}

/**
 * @return array<string, mixed>
 */
function benchReport(object $test, string $extension = 'json'): array|string
{
    $files = glob($test->dataset."/reports/stt-bench-*.{$extension}") ?: [];
    expect($files)->toHaveCount(1);

    return $extension === 'json' ? json_decode((string) file_get_contents($files[0]), true) : (string) file_get_contents($files[0]);
}

it('runs every model and vocabulary size once with the bench key and reports entity errors, WER, latency and cost', function () {
    $sent = [];
    Http::fake(function (Request $request) use (&$sent) {
        $body = json_decode($request->body(), true);
        $sent[] = ['auth' => $request->header('Authorization')[0] ?? null, 'body' => $body];
        // Обидва аудіо однакові: фрази йдуть по черзі (lena, sick) у кожному варіанті.
        $lena = count($sent) % 2 === 1;
        $text = match ($body['model']) {
            'elevenlabs/scribe-v2' => $lena ? 'Запиши Лєну на 15 годину нігті.' : 'Відміни всі мої записи на завтра.',
            default => $lena ? 'Запиши лену на пять' : 'отміни все на завтра',
        };

        return OpenRouterFake::sttResponse(OpenRouterFake::transcription($text, cost: 0.000153, seconds: 2.5));
    });

    $this->artisan('ai:stt-bench', [
        '--dataset' => $this->dataset,
        '--models' => 'elevenlabs/scribe-v2,deepgram/nova-3',
        '--keyterms' => '100,500',
        '--language' => 'uk',
    ])->expectsOutputToContain('варіантів 3')->assertSuccessful();

    $report = benchReport($this);
    $summary = collect($report['summary'])->keyBy('label');
    $scribe = $summary['elevenlabs/scribe-v2 · keyterms 150 · uk'];
    $nova = $summary['deepgram/nova-3 · keyterms 100 · uk'];

    expect(collect($sent)->pluck('auth')->unique()->all())->toBe(['Bearer sk-or-bench-test'])
        // Scribe: 100 і 150 (увесь словник); Nova-3: 100 і 500 → 100 — один варіант.
        ->and(collect($report['configs'])->map(fn (array $c): string => "{$c['model']}:{$c['keyterms_sent']}")->all())
        ->toBe(['elevenlabs/scribe-v2:100', 'elevenlabs/scribe-v2:150', 'deepgram/nova-3:100'])
        ->and($sent)->toHaveCount(6)
        ->and(collect($sent)->every(fn (array $call): bool => $call['body']['language'] === 'uk' && ! isset($call['body']['temperature'])))->toBeTrue()
        ->and(collect($sent)->map(fn (array $call): int => count($call['body']['keyterms']))->all())->toBe([100, 100, 150, 150, 100, 100])
        ->and($sent[0]['body']['keyterms'][0])->toBe('Клієнтка 1')
        ->and($sent[0]['body']['provider'])->toBe(['zdr' => true, 'data_collection' => 'deny'])
        ->and($scribe['entities'])->toBe(5)
        ->and($scribe['entity_errors'])->toBe(0)
        ->and($scribe['phrase_entity_accuracy'])->toEqual(1)
        ->and($scribe['wer'])->toBe(round(2 / 12, 4))
        ->and($scribe['cost_usd'])->toBe('0.000306')
        ->and($scribe['failures'])->toBe([])
        ->and($nova['entity_errors'])->toBe(3)
        ->and($nova['entity_errors_by_type'])->toBe(['action' => ['total' => 1, 'missed' => 1], 'date' => ['total' => 1, 'missed' => 0], 'name' => ['total' => 1, 'missed' => 0], 'service' => ['total' => 1, 'missed' => 1], 'time' => ['total' => 1, 'missed' => 1]])
        ->and($report['summary'][2]['model'])->toBe('deepgram/nova-3')
        ->and($report['calls'])->toHaveCount(6)
        ->and($report['calls'][0]['text'])->toBe('Запиши Лєну на 15 годину нігті.')
        ->and($report['stopped'])->toBeNull()
        ->and($report['vocabulary_source'])->toBe('vocabulary.txt')
        ->and(benchReport($this, 'md'))->toContain('| elevenlabs/scribe-v2 | 150 | uk | 0,0 % (0 з 5)');
});

it('sends no language for the auto variant and stops at the run budget', function () {
    Http::fake(fn () => OpenRouterFake::sttResponse(OpenRouterFake::transcription('Запиши Лену', cost: 0.000153, seconds: 2.5)));

    $this->artisan('ai:stt-bench', [
        '--dataset' => $this->dataset,
        '--models' => 'elevenlabs/scribe-v2',
        '--keyterms' => '0',
        '--language' => 'auto',
        '--max-usd' => '0.0002',
    ])->expectsOutputToContain('budget')->assertSuccessful();

    $body = OpenRouterFake::sent('audio/transcriptions')->sole();
    $report = benchReport($this);

    expect($body)->not->toHaveKeys(['language', 'keyterms'])
        ->and($report['stopped'])->toBe('budget')
        ->and($report['calls'])->toHaveCount(1)
        ->and($report['spent_usd'])->toBe('0.000153');
});

it('counts provider errors as missed entities and stops the run on an invalid bench key', function () {
    Http::fake(['*' => Http::sequence()
        ->push(['error' => ['code' => 502, 'message' => 'Bad gateway']], 502)
        ->push(['error' => ['code' => 401, 'message' => 'No auth credentials found']], 401)]);

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--models' => 'elevenlabs/scribe-v2', '--keyterms' => '0', '--language' => 'uk'])
        ->expectsOutputToContain('http_401')
        ->assertFailed();

    $report = benchReport($this);

    expect(collect($report['calls'])->pluck('error')->all())->toBe(['http_502', 'http_401'])
        ->and($report['summary'][0]['entity_errors'])->toBe(5)
        ->and($report['summary'][0]['wer'])->toEqual(1)
        ->and($report['summary'][0]['latency_p50_ms'])->toBeNull()
        ->and($report['stopped'])->toBe('http_401');
});

it('checks the dataset and estimates the cost without calls in a dry run', function () {
    Http::fake();

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--dry-run' => true])
        ->expectsOutputToContain('Фраз 2 × варіантів')
        ->expectsOutputToContain('mistralai/voxtral-small-transcribe-3-0 · keyterms 150 · auto')
        ->expectsOutputToContain('microsoft/mai-transcribe-2.5 · keyterms 0 · uk')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(is_dir($this->dataset.'/reports'))->toBeFalse();
});

it('reports every problem of the dataset and prepares lines for new audio files', function () {
    file_put_contents($this->dataset.'/audio/new-one.m4a', 'x');
    file_put_contents($this->dataset.'/notes.txt', 'не аудіо');
    benchPhrases($this, [
        ['id' => 'lena', 'audio' => 'audio/lena.m4a', 'text' => 'запиши Лену'],
        ['id' => 'lena', 'audio' => 'audio/sick.m4a', 'text' => 'дубль'],
        ['id' => 'gone', 'audio' => 'audio/gone.m4a', 'text' => 'файлу немає'],
        ['id' => 'empty', 'audio' => 'audio/sick.m4a', 'text' => ' '],
        ['id' => 'odd', 'audio' => 'audio/sick.m4a', 'text' => 'текст', 'entities' => [['type' => 'colour', 'text' => 'червоний']]],
        ['id' => 'up', 'audio' => '../secret.m4a', 'text' => 'текст'],
    ]);

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--dry-run' => true])
        ->expectsOutputToContain('id «lena» уже є')
        ->expectsOutputToContain('немає файлу audio/gone.m4a')
        ->expectsOutputToContain('Фраза empty: порожній еталон')
        ->expectsOutputToContain('Фраза odd: сутність #1')
        ->expectsOutputToContain('Фраза up: audio')
        ->expectsOutputToContain('Фраза lena: немає сутностей')
        ->assertFailed();

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--init' => true])->expectsOutputToContain('додано: 1')->assertSuccessful();

    $lines = array_map(fn (string $line): array => json_decode($line, true), file($this->dataset.'/phrases.jsonl', FILE_IGNORE_NEW_LINES) ?: []);

    expect(end($lines))->toBe(['id' => 'new-one', 'audio' => 'audio/new-one.m4a', 'text' => '', 'entities' => [], 'tags' => []]);
});

it('takes the vocabulary of a tenant when the dataset has none, and needs the bench key unless it runs on the stub', function () {
    unlink($this->dataset.'/vocabulary.txt');
    $owner = MasterApi::member('owner');
    $client = (string) Str::uuid7();
    Seed::db()->table('clients')->insert(['id' => $client, 'tenant_id' => $owner['tenant'], 'display_name' => 'Богдана']);
    $start = CarbonImmutable::now()->addDay();
    Seed::db()->table('appointments')->insert(Seed::appointment($owner['tenant'], $owner['staff'], $client, $start->toIso8601String(), $start->addHour()->toIso8601String()));
    $slug = (string) Seed::db()->table('tenants')->where('id', $owner['tenant'])->value('slug');
    config(['ai.providers.openrouter-bench.key' => null]);
    Http::fake();

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--models' => 'elevenlabs/scribe-v2', '--keyterms' => '500', '--language' => 'uk', '--tenant' => $slug])
        ->expectsOutputToContain('(tenant '.$slug.')')
        ->expectsOutputToContain('OPENROUTER_BENCH_API_KEY')
        ->assertFailed();

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--models' => 'elevenlabs/scribe-v2', '--keyterms' => '500', '--language' => 'uk', '--tenant' => $slug, '--stub' => true])
        ->expectsOutputToContain('Заглушка')
        ->assertSuccessful();

    Http::assertNothingSent();
    expect(benchReport($this)['provider'])->toBe('stub')
        ->and(benchReport($this)['calls'])->toHaveCount(2);

    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--dry-run' => true, '--tenant' => 'no-such-tenant'])->assertFailed();
    $this->artisan('ai:stt-bench', ['--dataset' => $this->dataset, '--dry-run' => true, '--models' => 'acme/whisper-x'])
        ->expectsOutputToContain('acme/whisper-x')
        ->assertFailed();
});
