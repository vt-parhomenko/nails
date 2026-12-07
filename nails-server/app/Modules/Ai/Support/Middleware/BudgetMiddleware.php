<?php

namespace App\Modules\Ai\Support\Middleware;

use App\Modules\Ai\Enums\StopReason;
use App\Modules\Ai\Support\AgentRun;
use App\Modules\Ai\Support\PromptSize;
use App\Modules\Billing\Contracts\CostEstimator;
use Closure;
use Laravel\Ai\Gateway\StepResult;
use Laravel\Ai\PendingStep;

/**
 * Зупинка ходу перед кроком (арх. 8.1, 8.9): Stop, якщо spent + worst_next > бюджет ходу (найгірша вартість кроку —
 * оцінка вхідних токенів × найдорожчий ZDR-ендпоінт найдорожчої моделі ланцюжка + max_tokens × ціна виходу), або якщо до
 * межі часу ходу лишилося менше ai.retry.min_remaining_seconds, або хід скасовано (майстер скасував чи нова команда
 * замінила цю, арх. 8.5.1), або викликач просить ескалацію (два невалідні propose_* поспіль, арх. 8.4). Причину пише в
 * AgentRun.
 */
final readonly class BudgetMiddleware
{
    public function __construct(private AgentRun $run, private CostEstimator $estimator) {}

    public function handle(PendingStep $step, Closure $next): StepResult
    {
        if ($this->run->cancelled()) {
            $this->run->stop(StopReason::Cancelled);

            return StepResult::stop();
        }

        if ($this->run->shouldEscalate()) {
            $this->run->stop(StopReason::Escalate);

            return StepResult::stop();
        }

        if ($this->run->remainingSeconds() < config()->integer('ai.retry.min_remaining_seconds', 5)) {
            $this->run->stop(StopReason::Timeout);

            return StepResult::stop();
        }

        $worstNext = $this->estimator->llm($this->run->models, PromptSize::tokens($step, $this->run->toolBytes), $this->run->maxTokens);

        if ($this->run->spentMicros() + $worstNext > $this->run->budgetMicros) {
            $this->run->stop(StopReason::Budget);

            return StepResult::stop();
        }

        /** @var StepResult */
        return $next($step);
    }
}
