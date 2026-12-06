<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/public/v1/b/{code}/days?from&to (арх. 7.5, 11.5; задача 1.3.3): дні з вікнами для перенесення запису.
 * Послуги й майстер — запису за кодом, тож у запиті лише період.
 */
final class AppointmentDaysRequest extends LocalDateRangeRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->periodRules();
    }

    protected function maxDays(): int
    {
        return PublicAvailabilityDaysRequest::MAX_DAYS;
    }
}
