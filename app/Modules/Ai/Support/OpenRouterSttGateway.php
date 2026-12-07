<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Contracts\SttGateway;
use App\Modules\Ai\Data\SttCall;
use App\Modules\Ai\Data\SttCallResult;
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
use Illuminate\Support\Str;
use Throwable;

/**
 * SttGateway на laravel/ai 1.5.0 (арх. 8.3): моделі ai.stt.models по черзі — наступна на таймаут, помилку з'єднання,
 * 5xx, 429, відмову чи порожній текст (перемикає наш код, а не models[]). Сам запит — SttTranscriber (той самий, що в
 * бенчі): input_audio, language: uk, keyterms у межах моделі, verbose_json там, де ендпоінт його підтримує, user (HMAC
 * тенанта) і session_id (хід) — лише для журналів OpenRouter, провайдеру не передаються.
 *
 * Кожна спроба — платний виклик через CostMeter: оцінка — тривалість × ціна секунди, факт — usage.cost і
 * X-Generation-Id; без usage.cost — секунди × ціна з ai_models (оцінка, дотягне FinalizeGenerationCost).
 */
final readonly class OpenRouterSttGateway implements SttGateway
{
    public function __construct(
        private SttTranscriber $transcriber,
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
        $options = ['user' => TenantHash::of($request->tenantId)];

        if ($request->turnId !== null) {
            $options['session_id'] = $request->turnId;
        }

        $call = new SttCall(
            audio: $request->audio,
            mimeType: $request->mimeType,
            model: $model,
            provider: $driver,
            language: config()->string('ai.stt.language', 'uk'),
            keyterms: SttTranscriber::keyterms($request->keyterms, $model),
            options: $options,
            timeoutSeconds: config()->integer('ai.stt.timeout', 15),
        );

        $estimate = $this->estimator->stt($model, $request->durationMs);
        $charge = new UsageCharge(UsageKind::Stt, UsagePurpose::Stt, $estimate);
        $usageEventId = null;

        /** @var Transcript $transcript */
        $transcript = $this->meter->meter($request->tenantId, $charge, function () use ($call, $request, $model, $driver, $fallback, $failed, $estimate, &$usageEventId): MeteredCall {
            [$record, $transcript] = $this->facts($this->transcriber->transcribe($call), $request, $model, $driver, $fallback, $failed, $estimate);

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
    private function facts(SttCallResult $result, SttRequest $request, string $model, string $driver, bool $fallback, array $failed, int $estimate): array
    {
        $generationId = $result->generationId ?? 'missing-'.Str::uuid7();
        $cost = $result->costMicros;
        $status = CostStatus::Final;

        if ($cost === null) {
            $status = CostStatus::Estimated;
            $cost = $result->audioSeconds === null ? $estimate : $this->estimator->stt($model, (int) round((float) $result->audioSeconds * 1000));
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
            audioSeconds: $result->audioSeconds,
            latencyMs: $result->latencyMs,
            turnId: $request->turnId,
        );

        return [$record, new Transcript(
            text: $result->text,
            words: $result->words,
            language: $result->language,
            model: $model,
            generationId: $record->externalId,
            fallbackUsed: $fallback,
            costMicros: $cost,
            audioSeconds: $result->audioSeconds,
            latencyMs: $result->latencyMs,
            usageEventId: null,
            failedAttempts: $failed,
        )];
    }
}
