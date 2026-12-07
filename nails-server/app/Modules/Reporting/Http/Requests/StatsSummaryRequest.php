<?php

namespace App\Modules\Reporting\Http\Requests;

use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/v1/stats/summary?from&to&staff (арх. 7.4, задача 1.2.10).
 */
final class StatsSummaryRequest extends LocalDateRangeRequest
{
    /** Найдовший період — рік, як у списку записів [П]. */
    public const int MAX_DAYS = 366;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->periodRules(), [
            /** Майстер (`staff_id`). Власник без параметра бачить статистику всієї студії; майстер студії — лише свою. */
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
