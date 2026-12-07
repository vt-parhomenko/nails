<?php

namespace App\Modules\Ai\Enums;

use App\Modules\Billing\Enums\SystemCostKind;

/**
 * Ключі OpenRouter з окремими лімітами (арх. 8.2): prod — лише продакшн-тенанти, nonprod — staging, CI й evals, bench —
 * бенч STT і експерименти. Витрати nonprod і bench щодня переносяться в system_costs (ai_key_usage_snapshots.key).
 */
enum OpenRouterKey: string
{
    case Prod = 'prod';
    case Nonprod = 'nonprod';
    case Bench = 'bench';

    /** Вид витрати поза тенантами; prod — витрати тенантів (usage_events), у system_costs не переноситься. */
    public function systemCostKind(): ?SystemCostKind
    {
        return match ($this) {
            self::Prod => null,
            self::Nonprod => SystemCostKind::Nonprod,
            self::Bench => SystemCostKind::SttBench,
        };
    }
}
