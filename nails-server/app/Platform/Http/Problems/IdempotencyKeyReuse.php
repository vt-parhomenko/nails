<?php

namespace App\Platform\Http\Problems;

/**
 * Той самий Idempotency-Key уже використано із запитом з іншим тілом (арх. 7.8, 7.11). Новий запит — новий ключ.
 */
final class IdempotencyKeyReuse extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'idempotency_key_reuse';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE);
    }
}
