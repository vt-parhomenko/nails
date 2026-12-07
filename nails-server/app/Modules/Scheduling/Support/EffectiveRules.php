<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Data\EffectiveBookingRules;
use App\Modules\Scheduling\Models\BookingRule;
use Illuminate\Container\Attributes\Scoped;

/**
 * Читає правила запису поточного тенанта (дефолтний рядок і періоди) для рушія вікон і контракту BookingRules
 * (арх. 4.4, 6.1, задача 1.2.3). Працює в транзакції тенанта (RLS і TenantScope); з БД без кешу, тож повторна
 * перевірка запису під спільним key(tenant, 'rules') бачить закомічені зміни правил.
 */
#[Scoped]
final class EffectiveRules
{
    /**
     * Правила для дат від $from до $to включно (Y-m-d); null — дефолтного рядка немає, тобто клієнтам записатися не можна.
     */
    public function timeline(string $from, string $to): ?BookingRulesTimeline
    {
        $rows = BookingRule::query()
            ->where(fn ($q) => $q->whereNull('date_from')->orWhere(fn ($q) => $q
                ->where('date_from', '<=', $to)
                ->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $from))))
            ->orderBy('date_from')
            ->get();

        $default = $rows->first(fn (BookingRule $rule): bool => $rule->date_from === null);

        if ($default === null) {
            return null;
        }

        $periods = [];

        foreach ($rows as $rule) {
            if ($rule->date_from !== null) {
                $periods[] = [
                    'id' => $rule->id,
                    'date_from' => $rule->date_from->toDateString(),
                    'date_to' => $rule->date_to?->toDateString(),
                    'values' => BookingRuleFields::values($rule, BookingRuleFields::PERIOD),
                ];
            }
        }

        return new BookingRulesTimeline(BookingRuleFields::values($default, BookingRuleFields::all()), $periods);
    }

    public function forDate(string $date): ?EffectiveBookingRules
    {
        return $this->timeline($date, $date)?->for($date);
    }
}
