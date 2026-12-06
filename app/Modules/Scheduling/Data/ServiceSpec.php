<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Catalog\Data\ServiceDetails;

/**
 * serviceSpec алгоритму (арх. 6.1–6.2) для одного майстра на одну дату: D = тривалість основної послуги чи комбо +
 * Σ додаткових, ціна — так само (обидві — як у цього майстра, staff_services), буфери bb/ba — з основної послуги чи
 * комбо, а якщо там null — з правил запису дати. Запис займає [t − bb, t + D + ba).
 */
final readonly class ServiceSpec
{
    /**
     * @param  list<ServiceDetails>  $services  послуги вибору так, як їх виконує майстер: основна чи комбо першою,
     *                                          далі додаткові (позиції запису, appointment_items)
     */
    public function __construct(
        public int $durationMin,
        public int $bufferBeforeMin,
        public int $bufferAfterMin,
        public int $priceAmount,
        public array $services = [],
    ) {}
}
