<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Data\AgentStep;
use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Enums\StopReason;
use Closure;

/**
 * Стан одного ходу в шлюзі (новий на кожен виклик AgentGateway::run, арх. 3.2 правило 6): бюджет і витрачене в
 * мікродоларах, межа часу ходу, кроки й причина зупинки. Його ділять middleware кроку (бюджет, облік).
 */
final class AgentRun
{
    /** @var list<AgentStep> */
    private array $steps = [];

    private int $spentMicros = 0;

    private ?StopReason $stopReason = null;

    private readonly float $deadline;

    /**
     * @param  list<string>  $models
     * @param  array<string, mixed>  $body  поля OpenRouter понад повідомлення (для ai_payloads)
     * @param  (Closure(): bool)|null  $cancelled  чи скасовано хід (перевіряє BudgetMiddleware перед кроком)
     * @param  (Closure(): bool)|null  $escalate  чи зупинити спробу для ескалації (перевіряє BudgetMiddleware перед кроком)
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly AiRole $role,
        public readonly string $usageProvider,
        public readonly array $models,
        public readonly array $body,
        public readonly int $maxTokens,
        public readonly int $budgetMicros,
        int $timeoutSeconds,
        public readonly ?string $turnId,
        public readonly int $toolBytes,
        private readonly ?Closure $cancelled = null,
        private readonly ?Closure $escalate = null,
    ) {
        $this->deadline = microtime(true) + $timeoutSeconds;
    }

    public function cancelled(): bool
    {
        return $this->cancelled !== null && ($this->cancelled)() === true;
    }

    public function shouldEscalate(): bool
    {
        return $this->escalate !== null && ($this->escalate)() === true;
    }

    public function remainingSeconds(): float
    {
        return $this->deadline - microtime(true);
    }

    public function spentMicros(): int
    {
        return $this->spentMicros;
    }

    public function addStep(AgentStep $step): void
    {
        $this->steps[] = $step;
        $this->spentMicros += $step->costMicros;
    }

    public function nextSeq(): int
    {
        return count($this->steps) + 1;
    }

    /** @return list<AgentStep> */
    public function steps(): array
    {
        return $this->steps;
    }

    public function stop(StopReason $reason): void
    {
        $this->stopReason ??= $reason;
    }

    public function stopReason(): ?StopReason
    {
        return $this->stopReason;
    }
}
