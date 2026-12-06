<?php

namespace App\Modules\Scheduling\Data;

use App\Platform\Support\TimeRange;

/**
 * Вільні вікна дня для клієнта (GET /api/public/v1/{slug}/availability/slots, арх. 7.5): початок і кінець кожного
 * вікна в UTC за зростанням, тривалість і ціна вибору.
 */
final readonly class ClientSlots
{
    /**
     * @param  list<string>  $addonIds
     * @param  list<TimeRange>  $windows
     */
    public function __construct(
        public string $serviceId,
        public array $addonIds,
        /** null — «будь-який вільний майстер» (арх. 6.4). */
        public ?string $staffId,
        public string $timezone,
        public string $date,
        /** Тривалість запису, хв; для «будь-якого» — найменша серед майстрів. */
        public int $durationMin,
        /** Ціна в копійках; для «будь-якого» — найменша серед майстрів. */
        public int $priceAmount,
        /** «від … ₴»: ціна послуги чи однієї з додаткових «від» або в майстрів різні ціни (арх. 6.4). */
        public bool $priceIsFrom,
        public string $currency,
        public array $windows,
    ) {}
}
