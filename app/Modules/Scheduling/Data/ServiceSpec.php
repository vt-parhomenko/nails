<?php

namespace App\Modules\Scheduling\Data;

/**
 * serviceSpec алгоритму (арх. 6.1–6.2): тривалість D і буфери bb/ba основної послуги (null у послузі — з правил
 * запису), ціна в копійках. Запис займає [t − bb, t + D + ba).
 */
final readonly class ServiceSpec
{
    public function __construct(
        public int $durationMin,
        public int $bufferBeforeMin,
        public int $bufferAfterMin,
        public int $priceAmount,
    ) {}
}
