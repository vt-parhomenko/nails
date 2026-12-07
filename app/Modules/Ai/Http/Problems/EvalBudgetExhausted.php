<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 429 ai_eval_budget_exhausted (арх. 7.11, 8.2, 8.10; задача 1.5.7): прогін evals витратив свій бюджет
 * (ai.evals.budgets) — кейс не виконується, раннер зупиняє прогін. Лише /internal/ai-eval/run у середовищі eval.
 */
final class EvalBudgetExhausted extends ApiProblem
{
    public const int STATUS = 429;

    public const string CODE = 'ai_eval_budget_exhausted';

    public function __construct(string $runId, string $spentUsd, string $budgetUsd)
    {
        parent::__construct(self::STATUS, self::CODE, extensions: [
            'run_id' => $runId,
            'spent_usd' => $spentUsd,
            'budget_usd' => $budgetUsd,
            // promptfoo читає error.code відповіді 429: quota_exceeded — жорстка квота, кейс падає одразу без повторів і
            // пауз (інакше раннер чекав би, ніби це тимчасовий ліміт запитів).
            'error' => ['code' => 'quota_exceeded', 'type' => 'insufficient_quota'],
        ]);
    }
}
