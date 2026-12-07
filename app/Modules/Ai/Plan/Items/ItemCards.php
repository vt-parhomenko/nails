<?php

namespace App\Modules\Ai\Plan\Items;

use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Plan\Blocks;
use App\Modules\Ai\Plan\PlanItem;

/**
 * Спільні блоки картки пункту (задача 1.5.6): чому пункт не можна виконати (warning) з найближчим вільним часом
 * (slot_chips — тап обирає альтернативу) і попередження перевірки.
 */
final class ItemCards
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function problem(PlanItem $item, ?string $slotKey = null): array
    {
        $problem = $item->problem();

        if ($problem === null || ($item->status === ItemValidation::NeedsInput && $problem['code'] === 'choose_client')) {
            return [];
        }

        $blocks = [Blocks::warning($problem['text'])];
        $alternatives = $item->alternatives();

        if ($slotKey !== null && $alternatives !== []) {
            $blocks[] = Blocks::slotChips($slotKey, (string) __('agent.card.alternatives'), $alternatives);
        }

        return $blocks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function warnings(PlanItem $item): array
    {
        return array_map(static fn (array $w): array => Blocks::warning($w['text']), $item->warnings());
    }
}
