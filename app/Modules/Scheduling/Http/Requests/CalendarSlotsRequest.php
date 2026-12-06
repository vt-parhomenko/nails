<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/v1/calendar/slots?from&to&staff&service&addons[] (сітка слотів дня, задача 1.4.13, арх. 7.24).
 */
final class CalendarSlotsRequest extends LocalDateRangeRequest
{
    /** Найдовший період: тиждень (сітку показують день «Сьогодні» чи день з «Тижня», віджет — сьогодні й завтра). */
    public const int MAX_DAYS = 7;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->periodRules(), [
            /** Майстер (`staff_id`). Власник без параметра бачить усіх активних майстрів; майстер студії — лише себе. */
            'staff' => ['nullable', 'uuid'],
            /**
             * Еталонна послуга (основна чи комбо) для всіх майстрів. Без параметра в кожного майстра своя — найкоротша
             * з онлайн-записом серед тих, які він виконує.
             */
            'service' => ['nullable', 'uuid', 'required_with:addons'],
            /** Додаткові до `service` (`addons[]=…`), до 10, без повторів; без `service` — 422. */
            'addons' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addons.*' => ['uuid', 'distinct'],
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

    public function serviceId(): ?string
    {
        $service = $this->validated('service');

        return is_string($service) ? strtolower($service) : null;
    }

    /**
     * @return list<string>
     */
    public function addonIds(): array
    {
        return PublicAvailabilitySlotsRequest::addonIdsOf($this);
    }
}
