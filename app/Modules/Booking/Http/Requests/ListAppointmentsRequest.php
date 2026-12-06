<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Enums\AppointmentStatus;
use App\Platform\Http\Requests\LocalDateRangeRequest;
use Illuminate\Validation\Rule;

/**
 * GET /api/v1/appointments?from&to&staff&status[]&cursor&per_page (арх. 7.4).
 */
final class ListAppointmentsRequest extends LocalDateRangeRequest
{
    public const int MAX_DAYS = 366;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return array_merge($this->periodRules(), [
            /** Майстер (`staff_id`). Власник бачить усіх; майстру студії доступний лише власний id. */
            'staff' => ['nullable', 'uuid'],
            /** Лише записи з цими статусами; без параметра — усі. */
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::enum(AppointmentStatus::class)],
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор наступної сторінки з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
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

    /**
     * @return list<string>
     */
    public function statuses(): array
    {
        $statuses = $this->validated('status');

        return is_array($statuses) ? array_values(array_unique(array_map('strval', $statuses))) : [];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50));
    }
}
