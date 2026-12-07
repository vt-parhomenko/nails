<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Data\SttCall;
use App\Modules\Ai\Data\SttCallResult;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Transcription;

/**
 * Один запит POST /api/v1/audio/transcriptions через laravel/ai 1.5.0 (арх. 8.3): input_audio (base64, формат із MIME),
 * language (якщо задано), keyterms, response_format: verbose_json і timestamp_granularities: [word] — лише моделям, чиї
 * доступні ZDR-ендпоінти їх підтримують (RequestParams::sttParameters; у Nova-3 немає timestamp_granularities); 400 на
 * verbose_json — повтор тієї самої моделі з json. temperature не надсилається (його немає в жодній STT-моделі),
 * provider {zdr, data_collection: deny} — завжди.
 *
 * Без обліку й перемикання моделей: це роблять OpenRouterSttGateway (CostMeter, Scribe → Nova) і бенч (ai:stt-bench).
 * words і usage.cost беруться з сирої відповіді (TranscriptionResponse SDK їх не мапить), id генерації — із заголовка
 * X-Generation-Id.
 */
final readonly class SttTranscriber
{
    public function __construct(private RequestParams $params) {}

    /**
     * @throws ModelChainUnavailable модель невідома каталогу чи без доступного ZDR-ендпоінта
     * @throws RequestException
     */
    public function transcribe(SttCall $call): SttCallResult
    {
        $parameters = $this->params->sttParameters($call->model);
        $verbose = in_array('response_format', $parameters, true) && config('ai.stt.response_format') === 'verbose_json';
        $started = hrtime(true);

        try {
            $response = $this->request($call, $parameters, $verbose);
        } catch (RequestException $e) {
            // Арх. 8.3: модель відповіла 400 на verbose_json — та сама модель з json.
            if (! $verbose || $e->response->status() !== 400) {
                throw $e;
            }

            $verbose = false;
            $response = $this->request($call, $parameters, false);
        }

        $latency = intdiv(hrtime(true) - $started, 1_000_000);
        $raw = $response->raw;
        $generationId = $raw?->header('X-Generation-Id');
        $seconds = $raw?->json('usage.seconds');
        $language = $raw?->json('language');

        return new SttCallResult(
            text: trim($response->text),
            words: self::words($raw?->json('words')),
            language: is_string($language) ? $language : null,
            generationId: is_string($generationId) && $generationId !== '' ? $generationId : null,
            costMicros: UsdMicros::fromJson($raw?->json('usage.cost')),
            audioSeconds: is_int($seconds) || is_float($seconds) ? number_format((float) $seconds, 3, '.', '') : null,
            keytermsSent: in_array('keyterms', $parameters, true) ? count($call->keyterms) : 0,
            verbose: $verbose,
            latencyMs: $latency,
        );
    }

    /**
     * Словник у межах моделі (арх. 8.3): ≤ ai.stt.max_keyterms (Nova-3 — топ-100, ai.stt.model_keyterms) по ≤ 50 символів,
     * без порожніх і повторів, у тому самому порядку. $modelCaps = false — без обмеження моделі (бенч перевіряє, чи
     * приймає модель більше).
     *
     * @param  list<string>  $keyterms
     * @return list<string>
     */
    public static function keyterms(array $keyterms, string $model, bool $modelCaps = true): array
    {
        $limit = config()->integer('ai.stt.max_keyterms', 500);

        if ($modelCaps) {
            $limit = (int) (config("ai.stt.model_keyterms.{$model}") ?? $limit);
        }

        $length = config()->integer('ai.stt.max_keyterm_length', 50);
        $result = [];

        foreach ($keyterms as $term) {
            if (count($result) >= $limit) {
                break;
            }

            $term = trim(preg_replace('/\s+/u', ' ', $term) ?? '');

            if ($term === '' || mb_strlen($term) > $length || in_array($term, $result, true)) {
                continue;
            }

            $result[] = $term;
        }

        return $result;
    }

    /**
     * @param  list<string>  $parameters
     */
    private function request(SttCall $call, array $parameters, bool $verbose): TranscriptionResponse
    {
        $options = ['provider' => ['zdr' => true, 'data_collection' => 'deny'], ...$call->options];

        if ($call->keyterms !== [] && in_array('keyterms', $parameters, true)) {
            $options['keyterms'] = $call->keyterms;
        }

        if ($verbose) {
            $options['response_format'] = 'verbose_json';

            if (in_array('timestamp_granularities', $parameters, true)) {
                $options['timestamp_granularities'] = array_values(array_map('strval', (array) config('ai.stt.timestamp_granularities', ['word'])));
            }
        }

        $pending = Transcription::fromBase64(base64_encode($call->audio), $call->mimeType)->timeout($call->timeoutSeconds);

        if ($call->language !== null) {
            $pending->language($call->language);
        }

        return $pending->withProviderOptions($options)->generate(provider: $call->provider, model: $call->model);
    }

    /**
     * Слова verbose_json без звукових подій (type: audio_event).
     *
     * @return list<array{word: string, start: float, end: float, confidence: float|null}>
     */
    private static function words(mixed $words): array
    {
        $result = [];

        foreach (is_array($words) ? $words : [] as $word) {
            if (! is_array($word) || ! is_string($word['word'] ?? null) || ($word['type'] ?? 'word') !== 'word') {
                continue;
            }

            $result[] = [
                'word' => $word['word'],
                'start' => (float) ($word['start'] ?? 0),
                'end' => (float) ($word['end'] ?? 0),
                'confidence' => isset($word['confidence']) && is_numeric($word['confidence']) ? (float) $word['confidence'] : null,
            ];
        }

        return $result;
    }
}
