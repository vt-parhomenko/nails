<?php

namespace App\Modules\Clients\Data;

use Carbon\CarbonImmutable;

/**
 * Клієнт для API майстра (арх. 4.5, 7.4): картка з лічильниками візитів і станом чорного списку.
 */
final readonly class ClientView
{
    public function __construct(
        public string $id,
        public string $displayName,
        public ?string $phoneE164,
        public ?string $notes,
        public ?string $firstChannel,
        public ?string $createdByStaffId,
        public ?string $preferredStaffId,
        public ?CarbonImmutable $blockedAt,
        public ?string $blockedReason,
        public ?string $blockedBy,
        public int $visitsCount,
        public int $completedVisitsCount,
        public int $noShowCount,
        public ?CarbonImmutable $lastVisitAt,
        public CarbonImmutable $createdAt,
        public int $version,
    ) {}
}
