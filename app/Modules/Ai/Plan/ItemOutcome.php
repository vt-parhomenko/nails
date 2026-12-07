<?php

namespace App\Modules\Ai\Plan;

/**
 * Що дав пункт плану в прогоні (задача 1.5.6): попередження (виконати можна), чого бракує (needs_input — дію в пробному
 * прогоні відкочено: наприклад, клієнтку ще не обрано) і результат справжнього виконання (id створеного).
 */
final readonly class ItemOutcome
{
    /**
     * @param  list<array{code: string, text: string}>  $warnings
     * @param  array{code: string, text: string}|null  $needs
     * @param  array<string, mixed>  $result
     */
    public function __construct(
        public array $warnings = [],
        public ?array $needs = null,
        public array $result = [],
    ) {}
}
