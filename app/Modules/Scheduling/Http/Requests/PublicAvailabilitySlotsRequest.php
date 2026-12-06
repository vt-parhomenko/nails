<?php

namespace App\Modules\Scheduling\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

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
            /** Основна послуга (`id` з bootstrap сторінки запису). */
            'service' => ['required', 'uuid'],
            /** Майстер (`staff_id`). У соло можна не вказувати: тоді — єдиний майстер, що приймає онлайн-запис. */
            'staff' => ['nullable', 'uuid'],
            /** Додаткові послуги — з'являться в задачі 1.2.4; поки список має бути порожнім. */
            'addons' => ['nullable', 'array', 'max:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function targetMessages(): array
    {
        return ['addons.max' => (string) __('booking.addons_unsupported')];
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

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::targetMessages();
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

    public function localDate(): string
    {
        return $this->string('date')->toString();
    }
}
