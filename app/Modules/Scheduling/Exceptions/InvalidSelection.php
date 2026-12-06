<?php

namespace App\Modules\Scheduling\Exceptions;

use App\Modules\Scheduling\Enums\SelectionField;
use RuntimeException;

/**
 * Вибір послуг чи майстра не підходить для запису (арх. 6.1, 6.4): послугу не можна забронювати, додаткова послуга
 * не належить до основної, майстер не приймає запис чи не виконує вибір, треба обрати майстра. $message — текст для
 * людини (локалізація uk), HTTP-шар віддає його як 422 з полем $field.
 */
final class InvalidSelection extends RuntimeException
{
    public function __construct(public readonly SelectionField $field, string $message)
    {
        parent::__construct($message);
    }
}
