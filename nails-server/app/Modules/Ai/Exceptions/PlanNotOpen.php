<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;

/**
 * План уже не можна змінити чи підтвердити (арх. 7.11, 8.5.4): stale — версія застаріла, план замінено, відхилено чи
 * виконано, або під час підтвердження змінилися передумови (тоді план уже має нову версію); expired — минув строк.
 * $card — свіжа картка плану для відповіді 409.
 */
final class PlanNotOpen extends RuntimeException
{
    public const string STALE = 'stale';

    public const string EXPIRED = 'expired';

    /**
     * @param  array<string, mixed>  $card
     */
    public function __construct(public readonly string $reason, public readonly array $card)
    {
        parent::__construct("The plan is not open: {$reason}.");
    }
}
