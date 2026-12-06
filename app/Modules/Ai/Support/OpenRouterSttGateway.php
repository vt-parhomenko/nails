<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\SttRequest;
use App\Modules\Ai\Data\Transcript;
use App\Modules\Ai\Exceptions\ModelChainUnavailable;
use App\Modules\Ai\Exceptions\SttFailed;
use App\Modules\Ai\Jobs\FinalizeGenerationCost;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\MeteredCall;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\TranscriptionResponse;
use Laravel\Ai\Transcription;
use Throwable;

/**
 * SttGateway на laravel/ai 1.5.0 (арх. 8.3): POST /api/v1/audio/transcriptions з input_audio (base64, m4a),
 * language: uk, keyterms у межах моделі, provider {zdr, data_collection: deny}, user (HMAC тенанта), session_id (хід).
 * response_format: verbose_json і timestamp_granularities: [word] — лише моделям, чиї ZDR-ендпоінти їх підтримують
 * (у Nova-3 немає timestamp_granularities); 400 на verbose_json — повтор тієї самої моделі з json. temperature не
 * надсилається (його немає в supported_parameters жодної моделі STT).
 *
 * Моделі ai.stt.models — по черзі: наступна на таймаут, помилку з'єднання, 5xx, 429 чи порожній текст (перемикає наш
 * код, а не models[]). Кожна спроба — платний виклик через CostMeter: оцінка — тривалість × ціна секунди, факт —
 * usage.cost і X-Generation-Id; без usage.cost — секунди × ціна з ai_models (оцінка, дотягне FinalizeGenerationCost).
 * words і usage.cost беруться з сирої відповіді: TranscriptionResponse SDK їх не мапить.
 */
final readonly class OpenRouterSttGateway implements SttGateway
{
    public function __construct(
        private RequestParams $params,
        private CostMeter $meter,
        private CostEstimator $estimator,
        private Dispatcher $bus,
        private ProviderErrors $errors,
    ) {}

    public function transcribe(SttRequest $request): Transcript
    {
        $driver = AiDriver::current();
        $failed = [];

        foreach (array_values(array_map('strval', (array) config('ai.stt.models'))) as $index => $model) {
            try {
                $transcript = $this->attempt($request, $model, $driver, $index > 0, $failed);
            } catch (InsufficientCredits|DailyAiLimitExceeded|UsageCostUnknown $e) {
                throw $e;
            } catch (ModelChainUnavailable $e) {
                $failed[] = ['model' => $model, 'error' => 'not_routable'];

                continue;
            } catch (Throwable $e) {
                $translated = $this->errors->translate($e) ?? throw $e;
                $failed[] = ['model' => $model, 'error' => $translated->reason];

                continue;
            }

            if (trim($transcript->text) === '') {
                $failed[] = ['model' => $model, 'error' => 'empty'];

                continue;
            }

            return $transcript;
        }

        throw new SttFailed($failed);
    }

    /**
     * @param  list<array{model: string, error: string}>  $failed
     */
    private function attempt(SttRequest $request, string $model, string $driver, bool $fallback, array $failed): Transcript
    {
        $parameters = $this->params->sttParameters($model);
        $verbose = in_array('response_format', $parameters, true) && config('ai.stt.response_format') === 'verbose_json';

        try {
            return $this->call($request, $model, $driver, $parameters, $verbose, $fallback, $failed);
        } catch (RequestException $e) {
            // Арх. 8.3: модель відповіла 400 на verbose_json — та сама модель з json.
            if (! $verbose || $e->response->status() !== 400) {
                throw $e;
            }

            return $this->call($request, $model, $driver, $parameters, false, $fallback, $failed);
        }
    }

    /**
     * @param  list<string>  $parameters
     * @param  list<array{model: string, error: string}>  $failed
     */
    private function call(SttRequest $request, string $model, string $driver, array $parameters, bool $verbose, bool $fallback, array $failed): Transcript
    {
        $options = [
            'provider' => ['zdr' => true, 'data_collection' => 'deny'],
            'user' => TenantHash::of($request->tenantId),
        ];

        if ($request->turnId !== null) {
            $options['session_id'] = $request->turnId;
        }

        $keyterms = self::keyterms($request->keyterms, $model);

        if ($keyterms !== [] && in_array('keyterms', $parameters, true)) {
            $options['keyterms'] = $keyterms;
        }

        if ($verbose) {
            $options['response_format'] = 'verbose_json';

            if (in_array('timestamp_granularities', $parameters, true)) {
                $options['timestamp_granularities'] = array_values(array_map('strval', (array) config('ai.stt.timestamp_granularities', ['word'])));
            }
        }

        $estimate = $this->estimator->stt($model, $request->durationMs);
        $charge = new UsageCharge(UsageKind::Stt, UsagePurpose::Stt, $estimate);

        $usageEventId = null;

        /** @var Transcript $transcript */
        $transcript = $this->meter->meter($request->tenantId, $charge, function () use ($request, $model, $driver, $options, $fallback, $failed, $estimate, &$usageEventId): MeteredCall {
            $started = hrtime(true);
            $response = Transcription::fromBase64(base64_encode($request->audio), $request->mimeType)
                ->language(config()->string('ai.stt.language', 'uk'))
                ->timeout(config()->integer('ai.stt.timeout', 15))
                ->withProviderOptions($options)
                ->generate(provider: $driver, model: $model);
            $latency = intdiv(hrtime(true) - $started, 1_000_000);
            [$record, $transcript] = $this->facts($response, $request, $model, $driver, $fallback, $failed, $estimate, $latency);

            return new MeteredCall($transcript, [$record], function (array $recorded) use (&$usageEventId, $record, $driver, $request): void {
                $first = $recorded[0];
                $usageEventId = $first->usageEventId;

                if ($record->costStatus === CostStatus::Estimated && $driver === AiDriver::OPENROUTER && ! $first->duplicate) {
                    $this->bus->dispatch((new FinalizeGenerationCost($request->tenantId, $record->externalId))->delay(60));
                }
            });
        });

        return $transcript->withUsageEvent($usageEventId);
    }

    /**
     * @param  list<array{model: string, error: string}>  $failed
     * @return array{UsageRecord, Transcript}
     */
    private function facts(TranscriptionResponse $response, SttRequest $request, string $model, string $driver, bool $fallback, array $failed, int $estimate, int $latency): array
    {
        $raw = $response->raw;
        $generationId = $raw?->header('X-Generation-Id');
        $generationId = is_string($generationId) && $generationId !== '' ? $generationId : 'missing-'.Str::uuid7();
        $seconds = $raw?->json('usage.seconds');
        $audioSeconds = is_int($seconds) || is_float($seconds) ? number_format((float) $seconds, 3, '.', '') : null;
        $cost = UsdMicros::fromJson($raw?->json('usage.cost'));
        $status = CostStatus::Final;

        if ($cost === null) {
            $status = CostStatus::Estimated;
            $cost = $audioSeconds === null ? $estimate : $this->estimator->stt($model, (int) round((float) $audioSeconds * 1000));
        }

        $record = new UsageRecord(
            tenantId: $request->tenantId,
            kind: UsageKind::Stt,
            purpose: UsagePurpose::Stt,
            provider: $driver,
            externalId: mb_substr($generationId, 0, 200),
            costMicros: $cost,
            costStatus: $status,
            model: $model,
            audioSeconds: $audioSeconds,
            latencyMs: $latency,
            turnId: $request->turnId,
        );

        $language = $raw?->json('language');

        return [$record, new Transcript(
            text: trim($response->text),
            words: self::words($raw?->json('words')),
            language: is_string($language) ? $language : null,
            model: $model,
            generationId: $record->externalId,
            fallbackUsed: $fallback,
            costMicros: $cost,
            audioSeconds: $audioSeconds,
            latencyMs: $latency,
            usageEventId: null,
            failedAttempts: $failed,
        )];
    }

    /**
     * Словник тенанта в межах моделі (арх. 8.3): ≤ ai.stt.max_keyterms (Nova-3 — топ-100) по ≤ 50 символів, без повторів.
     *
     * @param  list<string>  $keyterms
     * @return list<string>
     */
    private static function keyterms(array $keyterms, string $model): array
    {
        $limit = (int) (config("ai.stt.model_keyterms.{$model}") ?? config('ai.stt.max_keyterms', 500));
        $length = config()->integer('ai.stt.max_keyterm_length', 50);
        $result = [];

        foreach ($keyterms as $term) {
            $term = trim(preg_replace('/\s+/u', ' ', $term) ?? '');

            if ($term === '' || mb_strlen($term) > $length || in_array($term, $result, true)) {
                continue;
            }

            $result[] = $term;

            if (count($result) >= $limit) {
                break;
            }
        }

        return $result;
    }

    /**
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
