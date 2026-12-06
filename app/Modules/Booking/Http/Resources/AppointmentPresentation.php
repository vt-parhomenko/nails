<?php

namespace App\Modules\Booking\Http\Resources;

use App\Modules\Clients\Data\ClientSummary;
use Carbon\CarbonInterface;

/**
 * Спільний для сторінки записів контекст відповіді: часовий пояс і валюта тенанта (арх. 7.1) та клієнти,
 * завантажені одним запитом через ClientDirectory.
 */
final readonly class AppointmentPresentation
{
    /**
     * @param  array<string, ClientSummary>  $clients
     */
    public function __construct(
        public string $timezone,
        public string $currency,
        private array $clients = [],
    ) {}

    public function client(string $clientId): ?ClientSummary
    {
        return $this->clients[$clientId] ?? null;
    }

    /** Момент у зсуві часового поясу тенанта: `2026-12-07T12:00:00+02:00`. */
    public function moment(CarbonInterface $moment): string
    {
        return $moment->toImmutable()->setTimezone($this->timezone)->toIso8601String();
    }
}
