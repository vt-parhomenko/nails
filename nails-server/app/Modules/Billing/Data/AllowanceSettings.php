<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Billing\Support\CreditMath;
use App\Modules\Billing\Support\Decimal;
use InvalidArgumentException;

/**
 * Ліміт тенанта (рядок credit_allowances, арх. 4.9, 8.9): місячний обсяг і денний ліміт AI — у кредитах, частка
 * клієнтського агента в денному ліміті й націнка — десяткові рядки, бюджети ходу — собівартість у мікродоларах.
 */
final readonly class AllowanceSettings
{
    /**
     * @param  array<string, int>  $runBudgets  RunBudget value => мікродолари
     */
    public function __construct(
        public int $monthlyCredits,
        public int $dailyAiCap,
        public string $clientAgentShare,
        public string $markup,
        public array $runBudgets,
        public bool $smsEnabled,
    ) {
        if ($monthlyCredits < 0 || $dailyAiCap < 0) {
            throw new InvalidArgumentException('Credit amounts cannot be negative.');
        }

        if (! Decimal::isValid($clientAgentShare) || Decimal::scaled($clientAgentShare, 3) > 1000) {
            throw new InvalidArgumentException("Client agent share [{$clientAgentShare}] must be between 0 and 1.");
        }

        if (! Decimal::isValid($markup) || CreditMath::markupMilli($markup) < 1000 || CreditMath::markupMilli($markup) > 10_000) {
            throw new InvalidArgumentException("Markup [{$markup}] must be between 1 and 10.");
        }

        foreach (RunBudget::cases() as $budget) {
            if (! is_int($runBudgets[$budget->value] ?? null) || $runBudgets[$budget->value] < 0) {
                throw new InvalidArgumentException("Run budget [{$budget->value}] is missing or negative.");
            }
        }
    }

    /** Ліміт нового тенанта з config billing.defaults. */
    public static function defaults(): self
    {
        /** @var array{monthly_usd: string, daily_ai_usd: string, client_agent_share: string, markup: string, sms_enabled: bool, run_budgets_usd: array<string, string>} $defaults */
        $defaults = config('billing.defaults');

        return new self(
            monthlyCredits: CreditMath::usdToMicros($defaults['monthly_usd']),
            dailyAiCap: CreditMath::usdToMicros($defaults['daily_ai_usd']),
            clientAgentShare: $defaults['client_agent_share'],
            markup: $defaults['markup'],
            runBudgets: array_map(CreditMath::usdToMicros(...), $defaults['run_budgets_usd']),
            smsEnabled: $defaults['sms_enabled'],
        );
    }

    /** Найбільша частина денного ліміту AI, доступна клієнтському агенту (кредити). */
    public function clientAgentCap(): int
    {
        return intdiv($this->dailyAiCap * Decimal::scaled($this->clientAgentShare, 3), 1000);
    }

    public function markupMilli(): int
    {
        return CreditMath::markupMilli($this->markup);
    }

    public function runBudget(RunBudget $budget): int
    {
        return $this->runBudgets[$budget->value];
    }
}
