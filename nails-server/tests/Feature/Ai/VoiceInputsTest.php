<?php

use App\Modules\Ai\Actions\RecordDeviceTranscript;
use App\Modules\Ai\Actions\StoreVoiceInput;
use App\Modules\Ai\Data\NewVoiceInput;
use App\Modules\Ai\Data\VoiceInput;
use App\Modules\Ai\Enums\VoiceInputStatus;
use App\Modules\Ai\Enums\VoiceSttMode;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Ai\Exceptions\VoiceInputRejected;
use App\Modules\Ai\Support\VoiceRecognition;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Clients\Actions\SeedNameVariants;
use App\Modules\Identity\Data\Member;
use App\Modules\Identity\Enums\MembershipRole;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\Ai\AgentTurns;
use Tests\Support\Ai\OpenRouterFake;
use Tests\Support\Api\MasterApi;
use Tests\Support\Billing\Credits;
use Tests\Support\Schema\Seed;

/*
 * Голосові входи (задача 1.5.3; арх. 4.8, 8.3, 9.6): аудіо — на приватний диск voice з рядком voice_inputs і
 * retention_until; розпізнавання (VoiceRecognition — те, що зробить хід агента майстра 1.5.5) зі словником учасника як
 * keyterms через SttGateway (Scribe v2 → Nova-3, CostMeter) і записом результату чи відмови; fallback на імітованому
 * таймауті Scribe (критерій 1.5.3); ai:prune-voice-audio видаляє прострочене аудіо без позначки для датасету.
 * Відповіді OpenRouter — за документацією (STTResponse), як у SttGatewayTest.
 */

const VOICE_TRANSCRIPTIONS = OpenRouterFake::BASE.'/audio/transcriptions';

beforeEach(function () {
    Storage::fake('voice');
    OpenRouterFake::catalog();
    OpenRouterFake::swap();
    $this->owner = MasterApi::member('owner');
    $this->tenant = $this->owner['tenant'];
    $this->member = new Member($this->owner['membership'], $this->tenant, $this->owner['user'], MembershipRole::Owner, $this->owner['staff']);
    Credits::allowance($this->tenant);
});

function voiceM4a(): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/Support/Media/audio/tone-2500ms.m4a');
}

function storeVoice(object $test, ?string $audio = null, string $mime = 'audio/mp4', ?int $clientMs = null, ?CarbonImmutable $now = null, ?string $turn = null): VoiceInput
{
    return app(TenantDb::class)->run($test->tenant, fn (Connection $db): VoiceInput => app(StoreVoiceInput::class)->handle(
        $db,
        new NewVoiceInput($test->tenant, $audio ?? voiceM4a(), $mime, $clientMs, $turn),
        $now ?? CarbonImmutable::now(),
    ));
}

function voiceRow(string $id): object
{
    return DB::connection('pgsql_migrator')->table('voice_inputs')->where('id', $id)->sole();
}

/** WAV PCM 16 біт моно 16 кГц: $ms мілісекунд тиші. */
function voiceWav(int $ms): string
{
    $data = str_repeat("\x00\x00", 16 * $ms);

    return 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'.'fmt '.pack('VvvVVvv', 16, 1, 1, 16000, 32000, 2, 16).'data'.pack('V', strlen($data)).$data;
}

describe('storage', function () {
    it('stores the audio on the private disk with the duration from the file and the tenant retention', function () {
        $turn = AgentTurns::create($this->owner);
        $input = storeVoice($this, clientMs: 9_999, turn: $turn);
        $row = voiceRow($input->id);

        expect($input->status)->toBe(VoiceInputStatus::Stored)
            ->and($input->sttMode)->toBe(VoiceSttMode::Server)
            ->and($input->turnId)->toBe($turn)
            ->and($input->durationMs)->toBeBetween(2_480, 2_560)
            ->and($input->mimeType)->toBe('audio/mp4')
            ->and($input->audioPath)->toBe("{$this->tenant}/".CarbonImmutable::now()->utc()->format('Y-m')."/{$input->id}.m4a")
            ->and(Storage::disk('voice')->get($input->audioPath))->toBe(voiceM4a())
            ->and((int) $row->audio_bytes)->toBe(strlen(voiceM4a()))
            ->and(CarbonImmutable::parse($row->retention_until)->diffInDays(CarbonImmutable::now()->addDays(30), true))->toBeLessThan(0.01);

        Seed::db()->table('ai_settings')->insert(['tenant_id' => $this->tenant, 'audio_retention_days' => 7]);
        $short = storeVoice($this, voiceWav(3_000), 'audio/wav');

        expect($short->durationMs)->toBe(3_000)
            ->and($short->audioPath)->toEndWith('.wav')
            ->and($short->retentionUntil->diffInDays(CarbonImmutable::now()->addDays(7), true))->toBeLessThan(0.01);
    });

    it('takes the duration from the app when the format does not tell it, and rejects what STT cannot take', function () {
        expect(storeVoice($this, 'OggS'.str_repeat("\x01", 2_000), 'audio/ogg; codecs=opus', clientMs: 4_200)->durationMs)->toBe(4_200)
            // Без тривалості в запиті — оцінка за розміром згори (32 кбіт/с).
            ->and(storeVoice($this, 'OggS'.str_repeat("\x01", 20_000), 'audio/ogg')->durationMs)->toBe(5_001)
            // Доповнення кодека до 61 с — це 60 с.
            ->and(storeVoice($this, voiceWav(60_400), 'audio/wav')->durationMs)->toBe(60_000);

        $reasons = [];

        foreach ([
            ['', 'audio/mp4'],
            [str_repeat('x', 2 * 1024 * 1024 + 1), 'audio/mp4'],
            [voiceM4a(), 'video/quicktime'],
            [voiceWav(62_000), 'audio/wav'],
        ] as [$audio, $mime]) {
            try {
                storeVoice($this, $audio, $mime);
            } catch (VoiceInputRejected $e) {
                $reasons[] = $e->reason;
            }
        }

        expect($reasons)->toBe(['empty', 'too_large', 'unsupported_type', 'too_long'])
            ->and(Storage::disk('voice')->allFiles())->toHaveCount(3);
    });

    it('deletes the audio file when the transaction rolls back', function () {
        try {
            app(TenantDb::class)->run($this->tenant, function (Connection $db): void {
                app(StoreVoiceInput::class)->handle($db, new NewVoiceInput($this->tenant, voiceM4a(), 'audio/mp4'), CarbonImmutable::now());

                throw new RuntimeException('Something later in the request failed.');
            });
        } catch (RuntimeException) {
        }

        expect(Storage::disk('voice')->allFiles())->toBe([])
            ->and(DB::connection('pgsql_migrator')->table('voice_inputs')->count())->toBe(0);
    });

    it('records a transcript of the built-in Android recognition without audio', function () {
        $input = app(TenantDb::class)->run($this->tenant, fn (Connection $db): VoiceInput => app(RecordDeviceTranscript::class)
            ->handle($db, $this->tenant, ' запиши Лену на третю ', null, CarbonImmutable::now()));

        expect($input->sttMode)->toBe(VoiceSttMode::Device)
            ->and($input->status)->toBe(VoiceInputStatus::Transcribed)
            ->and($input->text)->toBe('запиши Лену на третю')
            ->and($input->audioPath)->toBeNull();
    });
});

describe('recognition', function () {
    beforeEach(function () {
        app(SeedNameVariants::class)->handle(Seed::db(), ['Олена' => ['Лена']]);
        $client = (string) Str::uuid7();
        Seed::db()->table('clients')->insert(['id' => $client, 'tenant_id' => $this->tenant, 'display_name' => 'Олена Петрук']);
        $start = CarbonImmutable::now()->addDay();
        Seed::db()->table('appointments')->insert(Seed::appointment($this->tenant, $this->owner['staff'], $client, $start->toIso8601String(), $start->addHour()->toIso8601String()));
    });

    it('transcribes a stored command with the member vocabulary as keyterms and records the result', function () {
        $input = storeVoice($this, turn: AgentTurns::create($this->owner));
        Http::fake([VOICE_TRANSCRIPTIONS => OpenRouterFake::sttResponse([
            'text' => 'Запиши Олену Петрук на завтра',
            'language' => 'uk',
            'duration' => 2.5,
            'words' => [
                ['word' => 'Запиши', 'start' => 0.0, 'end' => 0.4, 'type' => 'word', 'confidence' => 0.97],
                ['word' => 'Олену', 'start' => 0.4, 'end' => 0.8, 'type' => 'word', 'confidence' => 0.52],
                ['word' => 'Петрук', 'start' => 0.8, 'end' => 1.3, 'type' => 'word', 'confidence' => 0.44],
                ['word' => 'на', 'start' => 1.3, 'end' => 1.4, 'type' => 'word', 'confidence' => 0.99],
                ['word' => 'завтра', 'start' => 1.4, 'end' => 2.0, 'type' => 'word', 'confidence' => 0.95],
            ],
            'usage' => ['seconds' => 2.5, 'cost' => 0.000153],
        ], 'gen-voice-1')]);

        $result = app(VoiceRecognition::class)->transcribe($this->member, $input->id);
        $body = OpenRouterFake::sent('audio/transcriptions')->sole();
        $event = DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->sole();
        $row = voiceRow($input->id);

        expect($result->status)->toBe(VoiceInputStatus::Transcribed)
            ->and($result->text)->toBe('Запиши Олену Петрук на завтра')
            ->and($result->sttModel)->toBe('elevenlabs/scribe-v2')
            ->and($result->fallbackUsed)->toBeFalse()
            ->and($result->words)->toHaveCount(5)
            ->and($result->lowConfidenceSpans)->toEqual([['from' => 1, 'to' => 2, 'text' => 'Олену Петрук', 'start' => 0.4, 'end' => 1.3, 'confidence' => 0.44]])
            ->and($result->usageEventId)->toBe($event->id)
            ->and($result->attempts)->toBe([])
            ->and($body['input_audio'])->toBe(['data' => base64_encode(voiceM4a()), 'format' => 'm4a'])
            ->and($body['language'])->toBe('uk')
            ->and(array_slice($body['keyterms'], 0, 1))->toBe(['Олена'])
            ->and($body['keyterms'])->toContain('Петрук', 'гель-лак', 'Лена')
            ->and(count($body['keyterms']))->toBeLessThanOrEqual(500)
            ->and($event->external_id)->toBe('gen-voice-1')
            ->and($event->turn_id)->toBe($input->turnId)
            ->and($row->language)->toBe('uk')
            ->and((int) $row->latency_ms)->toBeGreaterThanOrEqual(0);
    });

    it('falls back to Nova-3 when Scribe times out and records the failed attempt', function () {
        $input = storeVoice($this);
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = json_decode($request->body(), true);

            if ($sent[array_key_last($sent)]['model'] === 'elevenlabs/scribe-v2') {
                throw new ConnectionException('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received');
            }

            return OpenRouterFake::sttResponse(OpenRouterFake::transcription('Запиши Олену на завтра', words: false), 'gen-nova-1');
        });

        $result = app(VoiceRecognition::class)->transcribe($this->member, $input->id);
        [$scribe, $nova] = $sent;

        expect($result->sttModel)->toBe('deepgram/nova-3')
            ->and($result->fallbackUsed)->toBeTrue()
            ->and($result->text)->toBe('Запиши Олену на завтра')
            ->and($result->attempts)->toEqual([['model' => 'elevenlabs/scribe-v2', 'error' => 'unavailable']])
            ->and($scribe['model'])->toBe('elevenlabs/scribe-v2')
            ->and($nova['model'])->toBe('deepgram/nova-3')
            ->and(count($nova['keyterms']))->toBeLessThanOrEqual(100)
            ->and((bool) voiceRow($input->id)->fallback_used)->toBeTrue()
            ->and(DB::connection('pgsql_migrator')->table('usage_events')->where('tenant_id', $this->tenant)->pluck('model')->all())->toBe(['deepgram/nova-3']);
    });

    it('records a failure when no model returns a text and when credits run out', function () {
        $input = storeVoice($this);
        Http::fake([VOICE_TRANSCRIPTIONS => Http::sequence()
            ->push(['error' => ['code' => 502, 'message' => 'Bad gateway']], 502)
            ->push(OpenRouterFake::transcription(''), 200, ['X-Generation-Id' => 'gen-empty'])]);

        expect(fn () => app(VoiceRecognition::class)->transcribe($this->member, $input->id))->toThrow(SttFailed::class);

        $row = voiceRow($input->id);
        expect($row->status)->toBe('failed')
            ->and($row->error_code)->toBe('stt_failed')
            ->and(json_decode($row->stt_attempts, true))->toEqual([
                ['model' => 'elevenlabs/scribe-v2', 'error' => 'unavailable'],
                ['model' => 'deepgram/nova-3', 'error' => 'empty'],
            ])
            ->and(Storage::disk('voice')->exists((string) $row->audio_path))->toBeTrue();

        $broke = MasterApi::member('owner');
        $other = new Member($broke['membership'], $broke['tenant'], $broke['user'], MembershipRole::Owner, $broke['staff']);
        $foreign = app(TenantDb::class)->run($broke['tenant'], fn (Connection $db): VoiceInput => app(StoreVoiceInput::class)
            ->handle($db, new NewVoiceInput($broke['tenant'], voiceM4a(), 'audio/mp4'), CarbonImmutable::now()));
        OpenRouterFake::swap();
        Http::fake();

        expect(fn () => app(VoiceRecognition::class)->transcribe($other, $foreign->id))->toThrow(InsufficientCredits::class)
            ->and(voiceRow($foreign->id)->error_code)->toBe('credits_exhausted');
        Http::assertNothingSent();
    });

    it('refuses to transcribe a voice input whose audio is gone', function () {
        $input = storeVoice($this);
        Storage::disk('voice')->delete((string) $input->audioPath);

        expect(fn () => app(VoiceRecognition::class)->transcribe($this->member, $input->id))
            ->toThrow(fn (VoiceInputRejected $e) => expect($e->reason)->toBe('no_audio'));
    });
});

describe('retention', function () {
    it('deletes audio past its retention date unless it is kept for the dataset', function () {
        $expired = storeVoice($this, now: CarbonImmutable::now()->subDays(31));
        $kept = storeVoice($this, now: CarbonImmutable::now()->subDays(40));
        $fresh = storeVoice($this, now: CarbonImmutable::now()->subDays(29));
        Seed::db()->table('voice_inputs')->where('id', $kept->id)->update(['keep_for_dataset' => true]);

        $this->artisan('ai:prune-voice-audio')->expectsOutputToContain(': 1.')->assertSuccessful();

        $expiredRow = voiceRow($expired->id);
        expect($expiredRow->audio_path)->toBeNull()
            ->and($expiredRow->audio_deleted_at)->not->toBeNull()
            ->and(Storage::disk('voice')->exists((string) $expired->audioPath))->toBeFalse()
            ->and(voiceRow($kept->id)->audio_path)->toBe($kept->audioPath)
            ->and(Storage::disk('voice')->exists((string) $kept->audioPath))->toBeTrue()
            ->and(voiceRow($fresh->id)->audio_path)->toBe($fresh->audioPath)
            ->and(Storage::disk('voice')->exists((string) $fresh->audioPath))->toBeTrue();

        // Повторний запуск нічого не робить.
        $this->artisan('ai:prune-voice-audio')->expectsOutputToContain(': 0.')->assertSuccessful();
    });

    it('schedules the audio retention daily in Kyiv time on one server', function () {
        app(ConsoleKernel::class)->all();
        $events = array_values(array_filter(app(Schedule::class)->events(), fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'ai:prune-voice-audio')));

        expect($events)->toHaveCount(1)
            ->and($events[0]->expression)->toBe('25 0 * * *')
            ->and($events[0]->timezone)->toBe('Europe/Kyiv')
            ->and($events[0]->onOneServer)->toBeTrue()
            ->and($events[0]->withoutOverlapping)->toBeTrue();
    });
});
