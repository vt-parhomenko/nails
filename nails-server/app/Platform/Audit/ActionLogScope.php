<?php

namespace App\Platform\Audit;

use Closure;
use Illuminate\Container\Attributes\Scoped;

/**
 * Пункт плану агента, який зараз виконується (арх. 4.8, 8.5.6; задача 1.5.6): рядки action_log, що їх пишуть доменні
 * Actions у межах within(), одразу отримують plan_id, item_id, зворотну операцію (inverse, reversible) і, для відкату,
 * undoes_log_id. Журнал append-only (UPDATE відкликано), тож поля плану заповнюються лише під час вставки.
 *
 * Самі Actions про план не знають: їх викликає PlanExecutor модуля Ai у within(), а правило зворотних операцій
 * ($inverse) дає теж він. Scoped: новий на кожен запит і задачу.
 */
#[Scoped]
final class ActionLogScope
{
    /** @var array{plan: string, item: string|null, inverse: (Closure(LoggedChange): (array<string, mixed>|null))|null, undoes: string|null}|null */
    private ?array $frame = null;

    /**
     * @template TResult
     *
     * @param  (Closure(LoggedChange): (array<string, mixed>|null))|null  $inverse  зворотна операція рядка (null — незворотний)
     * @param  Closure(): TResult  $fn
     * @return TResult
     */
    public function within(string $planId, ?string $itemId, ?Closure $inverse, ?string $undoesLogId, Closure $fn): mixed
    {
        $previous = $this->frame;
        $this->frame = ['plan' => $planId, 'item' => $itemId, 'inverse' => $inverse, 'undoes' => $undoesLogId];

        try {
            return $fn();
        } finally {
            $this->frame = $previous;
        }
    }

    /**
     * Колонки плану для рядка, що вставляється (поза within() — порожньо).
     *
     * @return array<string, mixed>
     */
    public function columns(LoggedChange $change): array
    {
        $frame = $this->frame;

        if ($frame === null) {
            return [];
        }

        $inverse = $frame['inverse'] === null ? null : ($frame['inverse'])($change);

        return [
            'plan_id' => $frame['plan'],
            'item_id' => $frame['item'],
            'inverse' => $inverse === null ? null : json_encode($inverse, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'reversible' => $inverse !== null,
            'undoes_log_id' => $frame['undoes'],
        ];
    }
}
