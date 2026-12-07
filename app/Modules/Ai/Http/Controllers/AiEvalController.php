<?php

namespace App\Modules\Ai\Http\Controllers;

use App\Modules\Ai\Enums\AiRole;
use App\Modules\Ai\Evals\EvalBudget;
use App\Modules\Ai\Evals\EvalCase;
use App\Modules\Ai\Evals\EvalKeyPolicy;
use App\Modules\Ai\Evals\EvalRunner;
use App\Modules\Ai\Http\Problems\EvalBudgetExhausted;
use App\Modules\Ai\Http\Problems\EvalNotAllowed;
use App\Modules\Ai\Http\Requests\RunEvalCaseRequest;
use App\Modules\Ai\Support\UsdMicros;
use App\Modules\Ops\Contracts\EvalFixtures;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Ендпоінт evals агента майстра для провайдера http promptfoo (арх. 8.10; задача 1.5.7). Існує лише в середовищі eval
 * (EvalAccess, bootstrap/app.php): фікстурна БД, «зараз» кейсу, ключ nonprod або заглушка.
 *
 * - POST /internal/ai-eval/run — один кейс: перевірка ключа (EvalKeyPolicy), бюджет прогону (EvalBudget; вичерпано —
 *   429 ai_eval_budget_exhausted ще до виклику моделі), хід на новому кабінеті (EvalRunner), оцінка (EvalScorer), JSON
 *   результату з вартістю й сумою прогону.
 * - GET /internal/ai-eval/preflight — чи готове середовище: драйвер, ключ, бюджети, ланцюжок моделей, фікстури.
 */
final class AiEvalController
{
    /**
     * @throws ValidationException
     */
    public function run(RunEvalCaseRequest $request, EvalRunner $runner, EvalBudget $budget, EvalKeyPolicy $policy, EvalFixtures $fixtures): JsonResponse
    {
        $reason = $policy->violation();

        if ($reason !== null) {
            throw new EvalNotAllowed($reason);
        }

        $runId = $request->runId();
        $kind = $request->budgetKind();

        if ($budget->exhausted($runId, $kind)) {
            throw new EvalBudgetExhausted($runId, UsdMicros::toDecimal($budget->spentMicros($runId)), UsdMicros::toDecimal($budget->limitMicros($kind)));
        }

        $models = $request->modelChain();
        $allowed = (array) config('ai.evals.models');

        if ($models !== null && array_diff($models, $allowed) !== []) {
            throw ValidationException::withMessages(['models' => 'Allowed models: '.implode(', ', $allowed).'.']);
        }

        $data = $request->evalCase() ?? throw ValidationException::withMessages(['case' => 'The case must be a JSON object.']);

        try {
            $fixture = is_string($data['fixture'] ?? null) ? $data['fixture'] : '';
            $case = EvalCase::fromArray($data, in_array($fixture, array_keys($fixtures->keys()), true) ? $fixtures->defaultNow($fixture) : 'now');
            $result = $runner->run($case, $models);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['case' => $e->getMessage()]);
        }

        $cost = (int) $result['metrics']['cost_micros'];
        $budget->add($runId, $cost);

        return response()->json([
            'run_id' => $runId,
            ...$result,
            'metrics' => [...$result['metrics'], 'cost_usd' => UsdMicros::toDecimal($cost)],
            'models' => $models ?? (array) config('ai.roles.'.AiRole::MasterAgent->value.'.models'),
            'run' => [
                'cases' => $budget->cases($runId),
                'spent_usd' => UsdMicros::toDecimal($budget->spentMicros($runId)),
                'budget_usd' => UsdMicros::toDecimal($budget->limitMicros($kind)),
            ],
        ]);
    }

    public function preflight(EvalKeyPolicy $policy, EvalBudget $budget, EvalFixtures $fixtures): JsonResponse
    {
        return response()->json([
            'driver' => config('ai.driver'),
            'key_name' => config('ai.driver') === 'stub' ? null : config('ai.openrouter.key_name'),
            'violation' => $policy->violation(),
            'models' => (array) config('ai.roles.'.AiRole::MasterAgent->value.'.models'),
            'allowed_models' => (array) config('ai.evals.models'),
            'budgets' => array_combine(EvalBudget::KINDS, array_map(static fn (string $kind): string => UsdMicros::toDecimal($budget->limitMicros($kind)), EvalBudget::KINDS)),
            'fixtures' => $fixtures->keys(),
        ]);
    }
}
