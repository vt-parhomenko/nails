<?php

namespace App\Modules\Ai\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 409 undo_conflict (арх. 7.11, 8.5.6): відкат не виконано — не останній план, минуло 24 год, уже відкочено, відкат
 * відкату, або після дії були конфліктні зміни (запис змінено, слот зайнято). detail — пояснення для майстра;
 * розширення undo_reason — причина, card — картка відкату з поясненням для кожного пункту (якщо є).
 */
final class UndoConflict extends ApiProblem
{
    public const int STATUS = 409;

    public const string CODE = 'undo_conflict';

    /**
     * @param  array<string, mixed>|null  $card
     */
    public function __construct(string $reason, ?array $card)
    {
        parent::__construct(self::STATUS, self::CODE, detail: (string) __('agent.plan.problem.undo_'.$reason), extensions: array_filter([
            'undo_reason' => $reason,
            'card' => $card,
        ], static fn (mixed $value): bool => $value !== null));
    }
}
