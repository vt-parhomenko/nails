<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Platform\Http\Requests\LocalDateRangeRequest;

/**
 * GET /api/v1/availability?service&addons[]&staff=any|id&from&to&exclude_appointment_id (арх. 7.4).
 */
final class StaffAvailabilityRequest extends LocalDateRangeRequest
{
    /** Найдовший період — як у календаря: тиждень чи місячний вид (до 6 тижнів). */
    public const int MAX_DAYS = 42;

    /** Значення staff для «будь-якого майстра». */
    public const string ANY_STAFF = 'any';

    /** staff: `any` або UUID майстра. */
    public const string STAFF_PATTERN = '/^(any|[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})$/D';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge($this->periodRules(), [
            /** Основна послуга чи комбо. */
            'service' => ['required', 'uuid'],
            /** Додаткові послуги до основної (`addons[]=…`), до 10, без повторів. */
            'addons' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addons.*' => ['uuid', 'distinct'],
            /**
             * Майстер (`staff_id`) або `any` — будь-який активний майстер, що виконує вибір (лише власник). Без
             * параметра — сам учасник.
             */
            'staff' => ['nullable', 'string', 'regex:'.self::STAFF_PATTERN],
            /**
             * Перенесення: запис, якого не рахувати зайнятим (арх. 6.2) — його власний час теж стає вільним. Запис має
             * бути видимий учаснику (майстру студії — лише свій), інакше 422.
             */
            'exclude_appointment_id' => ['nullable', 'uuid'],
        ]);
    }

    protected function maxDays(): int
    {
        return self::MAX_DAYS;
    }

    public function serviceId(): string
    {
        return strtolower($this->string('service')->toString());
    }

    /**
     * @return list<string>
     */
    public function addonIds(): array
    {
        return PublicAvailabilitySlotsRequest::addonIdsOf($this);
    }

    public function wantsAnyStaff(): bool
    {
        return $this->validated('staff') === self::ANY_STAFF;
    }

    public function excludeAppointmentId(): ?string
    {
        $id = $this->validated('exclude_appointment_id');

        return is_string($id) ? strtolower($id) : null;
    }

    public function staffId(): ?string
    {
        $staff = $this->validated('staff');

        return is_string($staff) && $staff !== self::ANY_STAFF ? strtolower($staff) : null;
    }
}
