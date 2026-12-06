<?php

namespace App\Modules\Booking\Data;

use App\Modules\Catalog\Enums\ServiceKind;

/**
 * Послуга у виконаних записах періоду (топ послуг, задача 1.2.10): назва й вид — з найновішої позиції запису
 * (знімок на момент запису), visits — у скількох виконаних записах вона була.
 */
final readonly class ServiceUsage
{
    public function __construct(
        public string $serviceId,
        public string $name,
        public ServiceKind $kind,
        public int $visits,
    ) {}
}
