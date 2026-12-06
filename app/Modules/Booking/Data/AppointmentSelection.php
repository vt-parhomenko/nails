<?php

namespace App\Modules\Booking\Data;

/**
 * Що й до кого записано (AppointmentSelections, задача 1.3.3): основна послуга чи комбо, додаткові в порядку позицій
 * запису й майстер. Перенесення клієнтом змінює лише час, тож вікна для нього рахуються саме для цього вибору.
 */
final readonly class AppointmentSelection
{
    /**
     * @param  list<string>  $addonIds
     */
    public function __construct(
        public string $serviceId,
        public array $addonIds,
        public string $staffId,
    ) {}
}
