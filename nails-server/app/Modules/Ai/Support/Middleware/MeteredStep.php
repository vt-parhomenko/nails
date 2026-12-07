<?php

namespace App\Modules\Ai\Support\Middleware;

use App\Modules\Ai\Actions\StoreAiPayload;
use App\Modules\Ai\Data\AgentStep;
use App\Modules\Ai\Jobs\FinalizeGenerationCost;
use App\Modules\Ai\Support\AgentRun;
use App\Modules\Ai\Support\PromptSize;
use App\Modules\Ai\Support\RetryPolicy;
use App\Modules\Ai\Support\StepPayload;
use App\Modules\Ai\Support\StepUsage;
use App\Modules\Billing\Contracts\CostEstimator;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\MeteredCall;
use App\Modules\Billing\Data\RecordedUsage;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Enums\CostStatus;
use App\Modules\Billing\Enums\UsageKind;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Laravel\Ai\Gateway\StepResponse;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;
use LogicException;

/**
 * Кожен крок LLM — платний виклик через CostMeter (арх. 8.0 п. 5, 8.9; CostRecorder арх. 8.1): перевірка лімітів тенанта
 * з оцінкою кроку → виклик (з одним повтором, RetryPolicy) → факт з usage.cost відповіді в usage_events і журналі
 * кредитів. Далі — крок в AgentRun, сирі запит і відповідь в ai_payloads, а для оцінки без usage.cost — задача
 * FinalizeGenerationCost (факт з /generation, ai-maint).
 */
final readonly class MeteredStep
{
    public function __construct(
        private AgentRun $run,
        private CostMeter $meter,
        private CostEstimator $estimator,
        private TenantDb $tenantDb,
        private StoreAiPayload $storePayload,
        private Dispatcher $bus,
    ) {}

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        $estimate = $this->estimator->llm($this->run->models, PromptSize::tokens($step, $this->run->toolBytes), $this->run->maxTokens);
        $charge = new UsageCharge(UsageKind::Llm, $this->run->role->purpose(), $estimate);

        /** @var StepResult */
        return $this->meter->meter($this->run->tenantId, $charge, function () use ($step, $next, $estimate): MeteredCall {
            $started = hrtime(true);
            /** @var StepResult $result */
            $result = RetryPolicy::run(function () use ($step, $next): StepResult {
                $result = $next($step);
                $result->response();

                return $result;
            }, $this->run->remainingSeconds());
            $response = $result->response() ?? throw new LogicException('A metered step has no response.');
            $latency = intdiv(hrtime(true) - $started, 1_000_000);
            $usage = StepUsage::from($response, $this->run, $step->model, $estimate, $latency, $this->estimator);

            return new MeteredCall($result, [$usage->record], fn (array $recorded) => $this->recorded($step, $response, $usage, $recorded[0]));
        });
    }

    /**
     * @return list<array{id: string, name: string, arguments: array<string, mixed>}>
     */
    private static function toolCalls(StepResponse $response): array
    {
        $calls = [];

        foreach ($response->toolCalls as $call) {
            /** @var array<string, mixed> $arguments */
            $arguments = $call->arguments;
            $calls[] = ['id' => $call->id, 'name' => $call->name, 'arguments' => $arguments];
        }

        return $calls;
    }

    private function recorded(PendingStep $step, StepResponse $response, StepUsage $usage, RecordedUsage $recorded): void
    {
        $this->run->addStep(new AgentStep(
            seq: $this->run->nextSeq(),
            model: $usage->model,
            provider: $usage->provider,
            generationId: $usage->record->externalId,
            finishReason: $response->finishReason->value,
            text: $response->text,
            toolCalls: self::toolCalls($response),
            promptTokens: (int) $usage->record->promptTokens,
            completionTokens: (int) $usage->record->completionTokens,
            costMicros: (int) $usage->record->costMicros,
            costStatus: $usage->record->costStatus,
            latencyMs: (int) $usage->record->latencyMs,
            usageEventId: $recorded->usageEventId,
        ));

        if ($recorded->duplicate) {
            return;
        }

        if (config()->boolean('ai.payloads.enabled')) {
            $request = StepPayload::request($step, $this->run->models, $this->run->body);
            $this->tenantDb->run($this->run->tenantId, fn (Connection $db) => $this->storePayload->handle(
                $db, $this->run->tenantId, $recorded->usageEventId, $request, StepPayload::response($response), CarbonImmutable::now(),
            ));
        }

        if ($usage->record->costStatus === CostStatus::Estimated && $this->run->usageProvider === 'openrouter') {
            $this->bus->dispatch((new FinalizeGenerationCost($this->run->tenantId, $usage->record->externalId))->delay(60));
        }
    }
}
