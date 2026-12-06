<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\BookingRulesPeriodChanges;
use App\Modules\Scheduling\Support\BookingRuleFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/booking-rules/periods/{id} (арх. 4.4, 7.4). Семантика PATCH: передані поля змінюються, решта
 * лишається; null у правилі — «як у загальних правилах», у date_to — безстроково.
 */
final class UpdateBookingRulesPeriodRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $fields = BookingRuleInput::periodFields(['sometimes', 'nullable']);

        return [
            /** Перша дата періоду (`YYYY-MM-DD`); нова — не раніше сьогодні. */
            'date_from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            /** Остання дата включно; `null` — безстроково. Періоди не перетинаються. */
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** Мінімальний час до запису для клієнтів, хв; `null` — як у загальних правилах. */
            'min_lead_minutes' => $fields['min_lead_minutes'],
            /** Горизонт, днів: дати періоду клієнти бачать не раніше ніж за стільки днів; `null` — як у загальних. */
            'horizon_days' => $fields['horizon_days'],
            /** Крок сітки, хв; `null` — як у загальних правилах. */
            'slot_step_minutes' => ['sometimes', 'nullable', 'integer', 'min:'.BookingRuleInput::SLOT_STEP_MIN, 'max:'.BookingRuleInput::SLOT_STEP_MAX],
            /** Перерва до запису, хв; `null` — як у загальних правилах. */
            'default_buffer_before_min' => $fields['default_buffer_before_min'],
            /** Перерва після запису, хв; `null` — як у загальних правилах. */
            'default_buffer_after_min' => $fields['default_buffer_after_min'],
            'compaction_enabled' => $fields['compaction_enabled'],
            'compaction_slots' => $fields['compaction_slots'],
            /** `auto` чи `manual`; `null` — як у загальних правилах. */
            'confirmation_mode' => $fields['confirmation_mode'],
            'allow_any_staff' => $fields['allow_any_staff'],
            /** Лише в загальних правилах (`PUT /booking-rules`). */
            'reminders_enabled' => ['missing'],
            /** Лише в загальних правилах (`PUT /booking-rules`). */
            'reminder_time' => ['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return BookingRuleInput::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['*.missing' => (string) __('scheduling.reminders_in_defaults')];
    }

    public function changes(): BookingRulesPeriodChanges
    {
        return new BookingRulesPeriodChanges(BookingRuleInput::values($this, ['date_from', 'date_to', ...BookingRuleFields::PERIOD]));
    }
}
