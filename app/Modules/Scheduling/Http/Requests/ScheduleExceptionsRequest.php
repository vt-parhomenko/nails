<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/v1/staff/{id}/schedule/exceptions?from&to (арх. 7.4): винятки, що зачіпають період.
 */
final class ScheduleExceptionsRequest extends LocalDateRangeRequest
{
    /** Найдовший період: рік. */
    public const int MAX_DAYS = 366;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->periodRules();
    }

    protected function maxDays(): int
    {
        return self::MAX_DAYS;
    }
}
