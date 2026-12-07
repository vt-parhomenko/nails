<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\NewScheduleException;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/staff/{id}/schedule/exceptions (арх. 4.4, 7.4): виняток розкладу на дату чи період.
 */
final class CreateScheduleExceptionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Перша дата (`YYYY-MM-DD`, не раніше сьогодні). */
            'date_from' => ['required', 'date_format:Y-m-d'],
            /** Остання дата включно; без неї — один день. Щонайбільше 366 дат. */
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            /** `day_off` — вихідний; `replace` — інтервали замість шаблону; `add_work` — додатковий робочий час; `add_break` — разова перерва чи зайнятість. */
            'mode' => ['required', Rule::enum(ExceptionMode::class)],
            /** Примітка для себе («лікар»), до 200 символів. */
            'note' => ['sometimes', 'nullable', 'string', 'max:'.ScheduleFields::NOTE_MAX, 'regex:'.ScheduleFields::PLAIN_TEXT],
            /** Інтервали: для `day_off` — немає; для `replace` — день без інтервалів вихідний; для `add_work` і `add_break` — хоча б один. */
            'intervals' => ['sometimes', 'list', 'max:'.ScheduleFields::EXCEPTION_INTERVALS_MAX],
            'intervals.*' => ['array:weekday,start,end,kind'],
            /** День тижня ISO (1 — понеділок … 7 — неділя); `null` — кожен день періоду. */
            'intervals.*.weekday' => ['sometimes', 'nullable', 'integer', 'between:1,7'],
            /** Початок, `HH:MM` у часовому поясі тенанта. */
            'intervals.*.start' => ['required', 'string', 'regex:'.ScheduleFields::START_TIME],
            /** Кінець, `HH:MM` (до `24:00`), пізніше за початок. */
            'intervals.*.end' => ['required', 'string', 'regex:'.ScheduleFields::END_TIME],
            /** `work` чи `break`; без значення — `break` для `add_break`, інакше `work`. */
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

    public function newException(): NewScheduleException
    {
        $mode = ExceptionMode::from($this->string('mode')->toString());
        $dateFrom = $this->string('date_from')->toString();
        $note = $this->input('note');

        return new NewScheduleException(
            dateFrom: $dateFrom,
            dateTo: $this->filled('date_to') ? $this->string('date_to')->toString() : $dateFrom,
            mode: $mode,
            intervals: ScheduleFields::intervals($this, $mode->onlyKind() ?? IntervalKind::Work),
            note: is_string($note) && trim($note) !== '' ? trim($note) : null,
        );
    }
}
