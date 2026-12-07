<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\ScheduleInterval;
use App\Modules\Scheduling\Enums\IntervalKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PUT /api/v1/staff/{id}/schedule/templates (арх. 4.4, 7.4): тижневий шаблон майстра цілком, чинний з valid_from.
 */
final class WeeklyTemplateRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** З якої дати діє шаблон (`YYYY-MM-DD`, не раніше сьогодні); без дати — з сьогодні. Пізніші версії замінюються. */
            'valid_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            /** Робочий час і перерви на дні тижня; день без інтервалів — вихідний, `[]` — вихідні щодня. */
            'intervals' => ['present', 'list', 'max:'.ScheduleFields::TEMPLATE_INTERVALS_MAX],
            'intervals.*' => ['array:weekday,start,end,kind'],
            /** День тижня ISO: 1 — понеділок … 7 — неділя. */
            'intervals.*.weekday' => ['required', 'integer', 'between:1,7'],
            /** Початок, `HH:MM` у часовому поясі тенанта. */
            'intervals.*.start' => ['required', 'string', 'regex:'.ScheduleFields::START_TIME],
            /** Кінець, `HH:MM` (до `24:00`), пізніше за початок: без змін через опівніч. */
            'intervals.*.end' => ['required', 'string', 'regex:'.ScheduleFields::END_TIME],
            /** `work` — робочий час (за замовчуванням), `break` — перерва в межах робочого часу. */
            'intervals.*.kind' => ['sometimes', Rule::enum(IntervalKind::class)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ScheduleFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ScheduleFields::messages();
    }

    public function validFrom(): ?string
    {
        $value = $this->validated('valid_from');

        return is_string($value) ? $value : null;
    }

    /**
     * @return list<ScheduleInterval>
     */
    public function intervals(): array
    {
        return ScheduleFields::intervals($this);
    }
}
