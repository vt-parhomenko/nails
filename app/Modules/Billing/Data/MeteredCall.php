<?php

namespace App\Modules\Billing\Data;

/**
 * Що повертає платний виклик усередині CostMeter::meter(): результат для викликача і факти витрат (один виклик агента
 * може мати кілька кроків LLM — кілька записів usage_events).
 *
 * @template TValue
 */
final readonly class MeteredCall
{
    /**
     * @param  TValue  $value
     * @param  list<UsageRecord>  $usage
     */
    public function __construct(
        public mixed $value,
        public array $usage,
    ) {}
}
