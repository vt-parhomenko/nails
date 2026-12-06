<?php

namespace App\Modules\Scheduling\Data;

use Carbon\CarbonImmutable;

/**
 * Відповідь GET /api/v1/calendar/slots (сітка слотів дня, задача 1.4.13, арх. 7.24): для кожного майстра, якого
 * бачить користувач, — вільні слоти кожної дати періоду з кроком сітки й станом «відкритий для клієнтів» або
 * причиною, чому ще ні. Записи, робочий час і перерви — у GET /calendar.
 */
final readonly class CalendarSlots
{
    /**
     * @param  list<string>  $addonIds  додаткові, обрані в запиті (порядок — як у послузі)
     * @param  list<StaffSlotGrid>  $staff  майстри в порядку показу
     */
    public function __construct(
        public string $from,
        public string $to,
        public string $timezone,
        public int $calendarVersion,
        /** Момент, на який пораховано «минуле» й мінімальний час до запису (початок наступної хвилини, AvailabilityCache). */
        public CarbonImmutable $asOf,
        /** Послуга з запиту; null — у кожного майстра своя еталонна послуга (найкоротша з онлайн-записом). */
        public ?string $serviceId,
        public array $addonIds,
        public array $staff,
    ) {}
}
