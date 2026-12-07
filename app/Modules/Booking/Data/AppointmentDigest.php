<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentSource;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Catalog\Enums\ServiceKind;
use Carbon\CarbonImmutable;

/**
 * Запис для інструментів агента майстра (задача 1.5.5, арх. 8.5.3): хто, коли, що, статус і звідки. clientName — ім'я
 * клієнта, як його записав майстер, або ім'я з форми запису, якщо клієнта не видно; clientComment — текст від клієнта
 * (вільне поле форми запису): агент загортає його в untrusted_text (арх. 8.8.7).
 */
final readonly class AppointmentDigest
{
    /**
     * @param  list<array{id: string, name: string, kind: ServiceKind, duration_min: int}>  $services  позиції за порядком
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public string $clientId,
        public string $clientName,
        public AppointmentStatus $status,
        public AppointmentSource $source,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public int $bufferBeforeMin,
        public int $bufferAfterMin,
        public array $services,
        public int $totalPriceAmount,
        public ?string $clientComment,
        public bool $outsideHours,
        public int $version,
    ) {}
}
