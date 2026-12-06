<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Data\EffectiveBookingRules;

/**
 * Ефективні правила запису по датах (арх. 4.4, 6.1): дефолтний рядок і періоди, що не перетинаються (EXCLUDE у БД).
 * На дату діє дефолт, поверх якого накладено непорожні поля періоду, що містить цю дату. Чиста логіка без БД.
 */
final readonly class BookingRulesTimeline
{
    private EffectiveBookingRules $defaultRules;

    /**
     * @param  array<string, int|bool|string|null>  $defaults  значення дефолтного рядка (BookingRuleFields::values)
     * @param  list<array{id: string, date_from: string, date_to: string|null, values: array<string, int|bool|string|null>}>  $periods
     */
    public function __construct(
        private array $defaults,
        private array $periods = [],
    ) {
        $this->defaultRules = EffectiveBookingRules::merge($defaults);
    }

    /**
     * Правила на локальну дату тенанта Y-m-d.
     */
    public function for(string $date): EffectiveBookingRules
    {
        foreach ($this->periods as $period) {
            if ($period['date_from'] <= $date && ($period['date_to'] === null || $date <= $period['date_to'])) {
                return EffectiveBookingRules::merge($this->defaults, $period['values'], $period['id']);
            }
        }

        return $this->defaultRules;
    }

    /**
     * Найбільший горизонт серед дефолту й періодів: далі за нього клієнту жодна дата не відкривається.
     */
    public function maxHorizonDays(): int
    {
        $max = $this->defaultRules->horizonDays;

        foreach ($this->periods as $period) {
            $max = max($max, (int) ($period['values']['horizon_days'] ?? 0));
        }

        return $max;
    }
}
