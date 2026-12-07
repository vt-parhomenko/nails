<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Support\BookingRuleFields;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/booking-rules (арх. 4.4, 7.4): загальні правила запису цілком — усі поля обов'язкові.
 */
final class BookingRulesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $fields = BookingRuleInput::periodFields(['required']);

        return [
            /** Мінімальний час до запису для клієнтів, хв (майстру не діє). */
            'min_lead_minutes' => $fields['min_lead_minutes'],
            /** На скільки днів уперед клієнти бачать вікна. */
            'horizon_days' => $fields['horizon_days'],
            /** Крок сітки вікон, хв; `null` — вікна впритул (крок = тривалість + перерви). */
            'slot_step_minutes' => ['present', 'nullable', 'integer', 'min:'.BookingRuleInput::SLOT_STEP_MIN, 'max:'.BookingRuleInput::SLOT_STEP_MAX],
            /** Перерва до запису, хв, — для послуг без власної. */
            'default_buffer_before_min' => $fields['default_buffer_before_min'],
            /** Перерва після запису, хв, — для послуг без власної. */
            'default_buffer_after_min' => $fields['default_buffer_after_min'],
            /** Ущільнення: клієнти бачать лише N вікон, найближчих до наявних записів (з 1.2.4). */
            'compaction_enabled' => $fields['compaction_enabled'],
            /** N для ущільнення. */
            'compaction_slots' => $fields['compaction_slots'],
            /** `auto` — запис одразу підтверджено, `manual` — підтверджує майстер. */
            'confirmation_mode' => $fields['confirmation_mode'],
            /** «Будь-який вільний майстер» на сторінці запису (лише студія, з 1.2.4). */
            'allow_any_staff' => $fields['allow_any_staff'],
            /** Нагадування клієнтам за день до візиту (з етапу 2). */
            'reminders_enabled' => ['required', 'boolean'],
            /** Час нагадування, `HH:MM` у часовому поясі тенанта. */
            'reminder_time' => ['required', 'string', 'regex:'.BookingRuleInput::TIME],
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
        return ['reminder_time.regex' => (string) __('scheduling.time_format')];
    }

    /**
     * @return array<string, int|bool|string|null>
     */
    public function ruleValues(): array
    {
        return BookingRuleInput::values($this, BookingRuleFields::all());
    }
}
