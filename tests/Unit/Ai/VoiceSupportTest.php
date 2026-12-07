<?php

use App\Modules\Ai\Bench\SttMetrics;
use App\Modules\Ai\Support\AudioDuration;
use App\Modules\Ai\Support\LowConfidenceSpans;
use App\Modules\Ai\Support\SttTranscriber;
use App\Modules\Ai\Support\TermList;
use App\Modules\Ai\Support\VoiceAudio;

/*
 * Допоміжні частини розпізнавання мовлення (задача 1.5.3, арх. 8.3, 8.10): тривалість аудіо з самого файлу (M4A від
 * MediaRecorder — moov на початку чи в кінці, WAV), межі словника (≤ 500 по ≤ 50 символів), ділянки з низькою
 * впевненістю, метрики бенчу (WER, CER, сутності з суржиком і варіантами).
 *
 * Фікстури M4A (tests/Support/Media/audio) — синтетичний тон, AAC 16 кГц моно 32 кбіт/с, як пише застосунок (ffmpeg 8:
 * sine 440 Гц 2,5 с з +faststart і 330 Гц 1,2 с з moov у кінці файлу, як у MediaRecorder).
 */

function voiceFixture(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 2)."/Support/Media/audio/{$name}");
}

/** WAV PCM 16 біт моно: заголовок RIFF + $ms мілісекунд тиші. */
function silentWav(int $ms, int $rate = 16000): string
{
    $data = str_repeat("\x00\x00", intdiv($rate * $ms, 1000));

    return 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'
        .'fmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
        .'data'.pack('V', strlen($data)).$data;
}

it('reads the duration of an M4A from its movie header, wherever the moov atom is', function () {
    expect(AudioDuration::milliseconds(voiceFixture('tone-2500ms.m4a'), 'audio/mp4'))->toBeBetween(2_480, 2_560)
        ->and(AudioDuration::milliseconds(voiceFixture('tone-1200ms-moov-last.m4a'), 'audio/m4a'))->toBeBetween(1_180, 1_260)
        // MIME «не той», але файл — MPEG-4 (ftyp): тривалість однаково з файлу.
        ->and(AudioDuration::milliseconds(voiceFixture('tone-2500ms.m4a'), 'application/octet-stream'))->toBeBetween(2_480, 2_560);
});

it('reads the duration of a WAV and gives up on other or broken files', function () {
    expect(AudioDuration::milliseconds(silentWav(3_200), 'audio/wav'))->toBe(3_200)
        ->and(AudioDuration::milliseconds(silentWav(800, 8000), 'audio/x-wav'))->toBe(800)
        ->and(AudioDuration::milliseconds('OggS'.str_repeat("\x00", 100), 'audio/ogg'))->toBeNull()
        ->and(AudioDuration::milliseconds(substr(voiceFixture('tone-2500ms.m4a'), 0, 200), 'audio/mp4'))->toBeNull()
        ->and(AudioDuration::milliseconds(str_repeat("\xff", 64), 'audio/mp4'))->toBeNull()
        ->and(AudioDuration::milliseconds('', 'audio/wav'))->toBeNull();
});

it('names audio files by tenant, month and voice input with an extension from the MIME type', function () {
    expect(VoiceAudio::path('t-1', 'v-1', '2026-12', 'audio/mp4; codecs=mp4a.40.2'))->toBe('t-1/2026-12/v-1.m4a')
        ->and(VoiceAudio::extension('audio/x-wav'))->toBe('wav')
        ->and(VoiceAudio::extension('audio/mpeg'))->toBe('mp3')
        ->and(VoiceAudio::baseMime(' Audio/MP4 ; codecs=x'))->toBe('audio/mp4');
});

it('keeps the vocabulary within 500 terms of up to 50 characters, without duplicates or junk', function () {
    $list = new TermList(500, 50);
    $list->addAll(['Олена', 'олена', '  Надія   Петрівна ', str_repeat('я', 51), '', 'гель-лак', "Мар'яна", '<script>', '15:00', '-лак']);

    foreach (range(1, 700) as $i) {
        $list->add("Термін {$i}");
    }

    expect(array_slice($list->all(), 0, 5))->toBe(['Олена', 'Надія Петрівна', 'гель-лак', "Мар'яна", 'Термін 1'])
        ->and($list->all())->toHaveCount(500)
        ->and($list->full())->toBeTrue()
        ->and(max(array_map('mb_strlen', $list->all())))->toBeLessThanOrEqual(50);
});

it('trims keyterms for each model: 500 by default, 100 for Nova-3, no cap on request', function () {
    $terms = array_map(fn (int $i): string => "Ім'я {$i}", range(1, 800));

    expect(SttTranscriber::keyterms($terms, 'elevenlabs/scribe-v2'))->toHaveCount(500)
        ->and(SttTranscriber::keyterms($terms, 'deepgram/nova-3'))->toHaveCount(100)
        ->and(SttTranscriber::keyterms($terms, 'deepgram/nova-3', modelCaps: false))->toHaveCount(500)
        ->and(SttTranscriber::keyterms(['А', 'А', ' ', str_repeat('б', 51)], 'deepgram/nova-3'))->toBe(['А']);
});

it('merges neighbouring low confidence words into spans', function () {
    $words = [
        ['word' => 'запиши', 'start' => 0.0, 'end' => 0.4, 'confidence' => 0.98],
        ['word' => 'Лєну', 'start' => 0.5, 'end' => 0.8, 'confidence' => 0.41],
        ['word' => 'Петрук', 'start' => 0.8, 'end' => 1.2, 'confidence' => 0.55],
        ['word' => 'на', 'start' => 1.2, 'end' => 1.3, 'confidence' => 0.97],
        ['word' => 'пятнацять', 'start' => 1.3, 'end' => 1.9, 'confidence' => 0.3],
        ['word' => 'нігті', 'start' => 1.9, 'end' => 2.3, 'confidence' => null],
    ];

    expect(LowConfidenceSpans::of($words, 0.6))->toBe([
        ['from' => 1, 'to' => 2, 'text' => 'Лєну Петрук', 'start' => 0.5, 'end' => 1.2, 'confidence' => 0.41],
        ['from' => 4, 'to' => 4, 'text' => 'пятнацять', 'start' => 1.3, 'end' => 1.9, 'confidence' => 0.3],
    ])->and(LowConfidenceSpans::of($words, 0.2))->toBe([]);
});

it('counts word and character errors on normalized text', function () {
    expect(SttMetrics::normalize("Запиши Лєну на п'ятнадцяту, гель-лак!"))->toBe('запиши лєну на пятнадцяту гель лак')
        ->and(SttMetrics::wordErrors('запиши Лену на пятнадцяту годину нігті', 'Запиши Лєну на 15 годину нігті.'))->toBe(['edits' => 2, 'length' => 6])
        ->and(SttMetrics::wordErrors('завтра вихідний', ''))->toBe(['edits' => 2, 'length' => 2])
        ->and(SttMetrics::charErrors('лена', 'лєна'))->toBe(['edits' => 1, 'length' => 4])
        ->and(SttMetrics::wordErrors('', 'щось'))->toBe(['edits' => 1, 'length' => 0]);
});

it('finds an entity by any accepted variant as whole words, forgiving surzhyk letters', function () {
    $hypothesis = 'Завтра на 12 отмєна, запиши іншу клієнтку Надю, вона вже була в нас';

    expect(SttMetrics::entityFound(['дванадцяту', '12', '12:00'], $hypothesis))->toBeTrue()
        ->and(SttMetrics::entityFound(['відміна', 'отмєна'], $hypothesis))->toBeTrue()
        ->and(SttMetrics::entityFound(['Надю'], $hypothesis))->toBeTrue()
        ->and(SttMetrics::entityFound(['Лену'], 'запиши Лєну на третю'))->toBeTrue()
        ->and(SttMetrics::entityFound(['Лену'], 'запиши Олену на третю'))->toBeFalse()
        ->and(SttMetrics::entityFound(['до пяти'], "а в п'ятницю з обіду до п'яти"))->toBeTrue()
        ->and(SttMetrics::entityFound(['Надю'], 'Надюша'))->toBeFalse()
        ->and(SttMetrics::entityFound(['гель-лак'], 'зняття гель лак'))->toBeTrue();
});

it('takes percentiles by the nearest rank', function () {
    expect(SttMetrics::percentile([900, 1200, 800, 4000, 1000], 50))->toBe(1000)
        ->and(SttMetrics::percentile([900, 1200, 800, 4000, 1000], 95))->toBe(4000)
        ->and(SttMetrics::percentile([], 50))->toBeNull();
});
