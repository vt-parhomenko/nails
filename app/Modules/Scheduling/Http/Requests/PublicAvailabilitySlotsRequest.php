<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;

/**
 * GET /api/public/v1/{slug}/availability/slots?service&staff&date (арх. 7.5).
 */
final class PublicAvailabilitySlotsRequest extends FormRequest
{
    /**
     * Послуга, майстер і додаткові послуги — спільні для days і slots.
     *
     * @return array<string, mixed>
     */
    public static function targetRules(): array
    {
        return [
            /** Основна послуга чи комбо (`id` з bootstrap сторінки запису). */
            'service' => ['required', 'uuid'],
            /**
             * Майстер (`staff_id`). Можна не вказувати: у соло — єдиний майстер, що приймає онлайн-запис; у студії з
             * увімкненим «будь-який вільний» (`allow_any_staff`) — будь-який майстер, що виконує вибір.
             */
            'staff' => ['nullable', 'uuid'],
            /** Додаткові послуги до основної (`addons[]=…`), до 10, без повторів. */
            'addons' => ['nullable', 'array', 'max:'.AvailabilityQuery::MAX_ADDONS],
            'addons.*' => ['uuid', 'distinct'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function addonIdsOf(Request $request): array
    {
        $addons = $request->input('addons', []);

        return is_array($addons) ? array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), $addons)) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(self::targetRules(), [
            /** Локальна дата тенанта, `YYYY-MM-DD`. */
            'date' => ['required', 'date_format:Y-m-d'],
        ]);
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

    /**
     * @return list<string>
     */
    public function addonIds(): array
    {
        return self::addonIdsOf($this);
    }

    public function localDate(): string
    {
        return $this->string('date')->toString();
    }
}
