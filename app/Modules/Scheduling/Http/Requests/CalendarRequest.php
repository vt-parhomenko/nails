<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/v1/calendar?from&to&staff (арх. 7.4).
 */
final class CalendarRequest extends LocalDateRangeRequest
{
    /** Найдовший період: місяць із запасом (тиждень — 7 днів, місячний вид — до 6 тижнів). */
    public const int MAX_DAYS = 42;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->periodRules(), [
            /** Майстер (`staff_id`). Власник без параметра бачить усіх активних майстрів; майстер студії — лише себе. */
            'staff' => ['nullable', 'uuid'],
        ]);
    }

    protected function maxDays(): int
    {
        return self::MAX_DAYS;
    }

    public function staffId(): ?string
    {
        $staff = $this->validated('staff');

        return is_string($staff) ? strtolower($staff) : null;
    }
}
