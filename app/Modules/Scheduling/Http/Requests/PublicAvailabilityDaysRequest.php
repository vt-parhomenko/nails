<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/public/v1/{slug}/availability/days?service&staff&from&to (арх. 7.5).
 */
final class PublicAvailabilityDaysRequest extends LocalDateRangeRequest
{
    /** Найдовший період: місячний календар із запасом (до 6 тижнів) або два місяці. */
    public const int MAX_DAYS = 62;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->periodRules(), PublicAvailabilitySlotsRequest::targetRules());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return PublicAvailabilitySlotsRequest::targetMessages();
    }

    protected function maxDays(): int
    {
        return self::MAX_DAYS;
    }

    public function serviceId(): string
    {
        return strtolower($this->string('service')->toString());
    }

    public function staffId(): ?string
    {
        $staff = $this->validated('staff');

        return is_string($staff) ? strtolower($staff) : null;
    }
}
