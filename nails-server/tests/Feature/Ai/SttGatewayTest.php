<?php

use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Ai\Support\TenantHash;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;

/*
 * Шлюз STT (задача 1.5.2, арх. 8.3): /audio/transcriptions з m4a, language: uk, keyterms у межах моделі, verbose_json зі
 * словами там, де ендпоінт це підтримує; Scribe v2 → Nova-3 на 5xx, 429, таймаут чи порожній текст; кожна спроба —
 * через CostMeter з usage.cost і X-Generation-Id. Відповіді — за документацією OpenRouter (STTResponse).
 */

const TRANSCRIPTIONS = OpenRouterFake::BASE.'/audio/transcriptions';

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-15 12:00', 'Europe/Kyiv'));
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    $this->tenant = MasterApi::member('owner')['tenant'];
    Credits::allowance($this->tenant);
    $this->turn = (string) Str::uuid7();
});

afterEach(fn () => CarbonImmutable::setTestNow());

/** @param list<string> $keyterms */
function voiceCommand(object $test, array $keyterms = ['Олена', 'гель-лак']): SttRequest
{
    return new SttRequest($test->tenant, str_repeat("\x00", 24_000), 'audio/mp4', 6_000, $keyterms, $test->turn);
}

it('transcribes m4a with Scribe v2 and records the cost from usage.cost and X-Generation-Id', function () {
    Http::fake([TRANSCRIPTIONS => OpenRouterFake::sttResponse(OpenRouterFake::transcription('Запиши Олену на завтра на десяту'), 'gen-stt-1')]);

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this));
    $body = OpenRouterFake::sent('audio/transcriptions')->sole();
    $event = DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->sole();

    expect($transcript->text)->toBe('Запиши Олену на завтра на десяту')
        ->and($transcript->model)->toBe('elevenlabs/scribe-v2')
        ->and($transcript->fallbackUsed)->toBeFalse()
        ->and($transcript->generationId)->toBe('gen-stt-1')
        ->and($transcript->words)->toHaveCount(6)
        ->and($transcript->words[1])->toBe(['word' => 'Олену', 'start' => 0.5, 'end' => 0.9, 'confidence' => 0.93])
        ->and($transcript->costMicros)->toBe(367)
        ->and($transcript->usageEventId)->toBe($event->id)
        ->and($body['model'])->toBe('elevenlabs/scribe-v2')
        ->and($body['input_audio'])->toBe(['data' => base64_encode(str_repeat("\x00", 24_000)), 'format' => 'm4a'])
        ->and($body['language'])->toBe('uk')
        ->and($body['keyterms'])->toBe(['Олена', 'гель-лак'])
        ->and($body['response_format'])->toBe('verbose_json')
        ->and($body['timestamp_granularities'])->toBe(['word'])
        ->and($body['provider'])->toBe(['zdr' => true, 'data_collection' => 'deny'])
        ->and($body['user'])->toBe(TenantHash::of($this->tenant))
        ->and($body['session_id'])->toBe($this->turn)
        ->and($body)->not->toHaveKeys(['temperature', 'prompt', 'diarize'])
        ->and($event->kind)->toBe('stt')
        ->and($event->purpose)->toBe('stt')
        ->and($event->external_id)->toBe('gen-stt-1')
        ->and((int) $event->cost_micros)->toBe(367)
        ->and($event->audio_seconds)->toBe('6.000');
});

it('falls back to Nova-3 on a 5xx and sends it only the parameters its endpoint supports', function () {
    Http::fake([TRANSCRIPTIONS => Http::sequence()
        ->push(['error' => ['code' => 503, 'message' => 'Provider overloaded']], 503)
        ->push(OpenRouterFake::transcription('Запиши Олену', words: false), 200, ['X-Generation-Id' => 'gen-nova'])]);
    $keyterms = array_map(fn (int $i): string => "термін {$i}", range(1, 150));

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this, $keyterms));
    [$scribe, $nova] = OpenRouterFake::sent('audio/transcriptions')->all();

    expect($transcript->model)->toBe('deepgram/nova-3')
        ->and($transcript->fallbackUsed)->toBeTrue()
        ->and($transcript->failedAttempts)->toBe([['model' => 'elevenlabs/scribe-v2', 'error' => 'unavailable']])
        ->and($transcript->words)->toBe([])
        ->and($scribe['keyterms'])->toHaveCount(150)
        ->and($nova['model'])->toBe('deepgram/nova-3')
        ->and($nova['keyterms'])->toHaveCount(100)
        ->and($nova['response_format'])->toBe('verbose_json')
        ->and($nova)->not->toHaveKeys(['timestamp_granularities', 'temperature'])
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->pluck('model')->all())->toBe(['deepgram/nova-3']);
});

it('falls back on a timeout and on an empty text, paying for the empty one', function () {
    Http::fake([TRANSCRIPTIONS => Http::sequence()
        ->push(OpenRouterFake::transcription(''), 200, ['X-Generation-Id' => 'gen-empty'])
        ->push(OpenRouterFake::transcription('Перерва з першої до другої'), 200, ['X-Generation-Id' => 'gen-ok'])]);

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this));

    expect($transcript->text)->toBe('Перерва з першої до другої')
        ->and($transcript->failedAttempts)->toBe([['model' => 'elevenlabs/scribe-v2', 'error' => 'empty']])
        ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->orderBy('external_id')->pluck('external_id')->all())->toBe(['gen-empty', 'gen-ok']);

    OpenRouterFake::swap();
    Http::fake(function (Request $request) {
        if (json_decode($request->body(), true)['model'] === 'elevenlabs/scribe-v2') {
            throw new ConnectionException('cURL error 28: Operation timed out after 15000 milliseconds');
        }

        return OpenRouterFake::sttResponse(OpenRouterFake::transcription('Запиши Олену'));
    });

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this));

    expect($transcript->model)->toBe('deepgram/nova-3')
        ->and($transcript->failedAttempts)->toBe([['model' => 'elevenlabs/scribe-v2', 'error' => 'unavailable']]);
});

it('repeats the same model with json when it rejects verbose_json', function () {
    Http::fake([TRANSCRIPTIONS => Http::sequence()
        ->push(['error' => ['code' => 400, 'message' => 'verbose_json is not supported by this provider']], 400)
        ->push(OpenRouterFake::transcription('Запиши Олену', words: false), 200, ['X-Generation-Id' => 'gen-json'])]);

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this));
    [$first, $second] = OpenRouterFake::sent('audio/transcriptions')->all();

    expect($transcript->model)->toBe('elevenlabs/scribe-v2')
        ->and($first['response_format'])->toBe('verbose_json')
        ->and($second)->not->toHaveKeys(['response_format', 'timestamp_granularities'])
        ->and($second['model'])->toBe('elevenlabs/scribe-v2');
});

it('fails when no model returns a text', function () {
    Http::fake([TRANSCRIPTIONS => Http::sequence()
        ->push(['error' => ['code' => 429, 'message' => 'Rate limit exceeded']], 429)
        ->push(['error' => ['code' => 502, 'message' => 'Bad gateway']], 502)]);

    expect(fn () => app(SttGateway::class)->transcribe(voiceCommand($this)))
        ->toThrow(fn (SttFailed $e) => expect($e->attempts)->toBe([
            ['model' => 'elevenlabs/scribe-v2', 'error' => 'unavailable'],
            ['model' => 'deepgram/nova-3', 'error' => 'unavailable'],
        ]));
});

it('estimates the cost from usage.seconds without usage.cost and finalizes it from /generation', function () {
    Http::fake([
        TRANSCRIPTIONS => OpenRouterFake::sttResponse(OpenRouterFake::transcription('Запиши Олену', cost: null, seconds: 6.0), 'gen-stt-est'),
        OpenRouterFake::BASE.'/generation*' => Http::response(['data' => ['id' => 'gen-stt-est', 'total_cost' => 0.00036, 'model' => 'elevenlabs/scribe-v2']]),
    ]);

    $transcript = app(SttGateway::class)->transcribe(voiceCommand($this));
    $event = DB::connection('pgsql_migrator')->table('usage_events')->where('external_id', 'gen-stt-est')->sole();

    // 6 с × $0.0000611111111111/с = $0.000366667 → 367 мкдол (угору); факт — $0.00036.
    expect($transcript->costMicros)->toBe(367)
        ->and($event->cost_status)->toBe('final')
        ->and((int) $event->cost_micros)->toBe(360);
});

it('does not call OpenRouter without credits and trims the vocabulary to 50 characters per term', function () {
    $other = MasterApi::member('owner')['tenant'];
    Http::fake([TRANSCRIPTIONS => OpenRouterFake::sttResponse(OpenRouterFake::transcription('Так'))]);

    expect(fn () => app(SttGateway::class)->transcribe(new SttRequest($other, 'audio', 'audio/mp4', 1_000)))->toThrow(InsufficientCredits::class);
    Http::assertNothingSent();

    app(SttGateway::class)->transcribe(voiceCommand($this, ['  Олена  Петрівна ', str_repeat('я', 51), 'Олена Петрівна', '']));

    expect(OpenRouterFake::sent('audio/transcriptions')->sole()['keyterms'])->toBe(['Олена Петрівна']);
});
