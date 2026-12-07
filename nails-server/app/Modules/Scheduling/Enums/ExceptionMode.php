<?php

namespace App\Modules\Scheduling\Enums;

/**
 * Режим винятку розкладу (арх. 4.4, 6.2). Пізніший виняток на ту саму дату має пріоритет.
 */
enum ExceptionMode: string
{
    /** Вихідний: робочого часу немає. Без інтервалів. */
    case DayOff = 'day_off';

    /** Інтервали винятку замість шаблону; день тижня без інтервалів — вихідний. */
    case Replace = 'replace';

    /** Додатковий робочий час поверх того, що вже є. Лише інтервали work. */
    case AddWork = 'add_work';

    /** Разова перерва чи зайнятість («зайнята 14–15»). Лише інтервали break. */
    case AddBreak = 'add_break';

    /**
     * Тип інтервалів, які допускає режим: null — будь-які (replace); для day_off інтервалів немає взагалі.
     */
    public function onlyKind(): ?IntervalKind
    {
        return match ($this) {
            self::AddWork => IntervalKind::Work,
            self::AddBreak => IntervalKind::Break,
            self::DayOff, self::Replace => null,
        };
    }

    /** Чи потрібен хоча б один інтервал. */
    public function requiresIntervals(): bool
    {
        return $this === self::AddWork || $this === self::AddBreak;
    }

    /** Чи допускає режим інтервали взагалі. */
    public function allowsIntervals(): bool
    {
        return $this !== self::DayOff;
    }
}
