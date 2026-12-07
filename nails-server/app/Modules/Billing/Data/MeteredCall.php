<?php

namespace App\Modules\Billing\Data;

use Closure;

/**
 * Що повертає платний виклик усередині CostMeter::meter(): результат для викликача і факти витрат (один виклик агента
 * може мати кілька кроків LLM — кілька записів usage_events). $recorded (задача 1.5.2) отримує записані факти в тому
 * самому порядку — шлюз AI бере з них id рядків usage_events для кроків ходу й ai_payloads.
 *
 * @template TValue
 */
final readonly class MeteredCall
{
    /**
     * @param  TValue  $value
     * @param  list<UsageRecord>  $usage
     * @param  (Closure(list<RecordedUsage>): void)|null  $recorded
     */
    public function __construct(
        public mixed $value,
        public array $usage,
        public ?Closure $recorded = null,
    ) {}
}
