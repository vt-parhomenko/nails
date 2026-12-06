<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Data\BookingRulesPeriodView;
use App\Modules\Scheduling\Data\BookingRulesView;
use App\Modules\Scheduling\Models\BookingRule;

/**
 * Читання правил запису для API майстра (арх. 7.4): загальні правила й періоди. Працює в транзакції тенанта.
 */
final class BookingRulesViews
{
    public function defaults(): ?BookingRulesView
    {
        $rule = BookingRule::query()->defaults()->first();

        return $rule === null ? null : new BookingRulesView($rule->id, BookingRuleFields::values($rule, BookingRuleFields::all()), $rule->version);
    }

    /**
     * Чинні й майбутні періоди (минулі — історія, її видно в журналі змін) за датою початку.
     *
     * @return list<BookingRulesPeriodView>
     */
    public function periods(string $today): array
    {
        return array_values(BookingRule::query()
            ->whereNotNull('date_from')
            ->where(fn ($q) => $q->whereNull('date_to')->orWhere('date_to', '>=', $today))
            ->orderBy('date_from')
            ->get()
            ->map(fn (BookingRule $rule): BookingRulesPeriodView => self::period($rule))
            ->all());
    }

    public function find(string $periodId): ?BookingRulesPeriodView
    {
        $rule = BookingRule::query()->whereNotNull('date_from')->find($periodId);

        return $rule === null ? null : self::period($rule);
    }

    private static function period(BookingRule $rule): BookingRulesPeriodView
    {
        return new BookingRulesPeriodView(
            id: $rule->id,
            dateFrom: (string) $rule->date_from?->toDateString(),
            dateTo: $rule->date_to?->toDateString(),
            values: BookingRuleFields::values($rule, BookingRuleFields::PERIOD),
            version: $rule->version,
        );
    }
}
