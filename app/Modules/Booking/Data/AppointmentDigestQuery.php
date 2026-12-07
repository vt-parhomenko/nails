<?php

namespace App\Modules\Booking\Data;

use App\Modules\Booking\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Вибірка записів для інструментів агента майстра (get_day, get_appointments, get_client, check_slot; задача 1.5.5,
 * арх. 8.5.3): записи, що починаються в [$from, $to), лише видимі учаснику (VisibleToActor), за потреби — одного
 * майстра, клієнта, статусів чи з точним часом початку.
 */
final readonly class AppointmentDigestQuery
{
    public const int MAX_LIMIT = 200;

    /**
     * @param  list<AppointmentStatus>  $statuses  порожній — будь-який статус
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        /** null — усі майстри, яких бачить учасник. */
        public ?string $staffId = null,
        public ?string $clientId = null,
        public array $statuses = [],
        /** Лише записи з цим моментом початку («на дванадцяту»). */
        public ?CarbonImmutable $startsAt = null,
        public int $limit = 50,
        /** Найновіші першими (останні візити клієнта); інакше за зростанням початку. */
        public bool $newestFirst = false,
    ) {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('An appointment digest limit must be 1–'.self::MAX_LIMIT.'.');
        }
    }
}
