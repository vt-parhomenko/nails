<?php

namespace App\Modules\Ai\Support;

use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Illuminate\Support\Str;
use Laravel\Ai\Gateway\StepResponse;

/**
 * Факт кроку LLM з відповіді OpenRouter (арх. 8.9, крок 3; CostRecorder арх. 8.1): id генерації (id відповіді), модель,
 * що фактично відповіла (запасна з models[] — тут), провайдер, токени (з кешованими й reasoning) і usage.cost у доларах.
 * Немає usage.cost — оцінка за токенами × найдорожчий ZDR-ендпоінт фактичної моделі (cost_status = estimated), факт
 * дотягне FinalizeGenerationCost з /generation.
 */
final readonly class StepUsage
{
    public function __construct(
        public UsageRecord $record,
        public string $model,
        public ?string $provider,
    ) {}

    public static function from(StepResponse $response, AgentRun $run, string $requestedModel, int $estimateMicros, int $latencyMs, CostEstimator $estimator): self
    {
        $raw = $response->raw;
        $model = self::string($raw?->json('model')) ?? $response->meta->model ?? $requestedModel;
        $generationId = self::string($raw?->json('id')) ?? self::string($raw?->header('X-Generation-Id')) ?? 'missing-'.Str::uuid7();
        $prompt = $response->usage->inputTokens;
        $completion = $response->usage->outputTokens;
        $cost = UsdMicros::fromJson($raw?->json('usage.cost'));
        $status = CostStatus::Final;

        if ($cost === null) {
            $status = CostStatus::Estimated;

            try {
                $cost = $estimator->llm([$model], $prompt, $completion);
            } catch (UsageCostUnknown) {
                $cost = $estimateMicros;
            }
        }

        return new self(
            record: new UsageRecord(
                tenantId: $run->tenantId,
                kind: UsageKind::Llm,
                purpose: $run->role->purpose(),
                provider: $run->usageProvider,
                externalId: mb_substr($generationId, 0, 200),
                costMicros: $cost,
                costStatus: $status,
                model: mb_substr($model, 0, 200),
                promptTokens: $prompt,
                completionTokens: $completion,
                cachedTokens: $response->usage->cacheReadInputTokens,
                reasoningTokens: $response->usage->reasoningTokens,
                latencyMs: $latencyMs,
                turnId: $run->turnId,
            ),
            model: $model,
            provider: self::string($raw?->json('provider')),
        );
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
