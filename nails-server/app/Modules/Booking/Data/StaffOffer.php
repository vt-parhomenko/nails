<?php

namespace App\Modules\Booking\Data;

/**
 * Послуга так, як її виконує майстер, для карток сторінки запису (арх. 6.4, 11.4, 11.6; задача 1.3.2): ціна й
 * тривалість з перевизначеннями staff_services. Острівець з них рахує ціну вибору для майстра й «від …» для
 * «будь-якого вільного».
 */
final readonly class StaffOffer
{
    public function __construct(
        public string $serviceId,
        public int $durationMin,
        /** Копійки. */
        public int $priceAmount,
        /**
         * Лише для комбо: сума цін складових у цього майстра (копійки) — бейдж знижки, якщо комбо дешевше (арх. 11.4).
         * Для інших послуг — null.
         */
        public ?int $regularPriceAmount = null,
    ) {}
}
