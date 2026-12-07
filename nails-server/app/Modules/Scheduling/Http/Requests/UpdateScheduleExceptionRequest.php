<?php

namespace App\Modules\Scheduling\Http\Requests;

use App\Modules\Scheduling\Data\ScheduleExceptionChanges;
use App\Modules\Scheduling\Enums\ExceptionMode;
use App\Modules\Scheduling\Enums\IntervalKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/v1/staff/{id}/schedule/exceptions/{exception} (арх. 4.4, 7.4). Семантика PATCH: передані поля
 * змінюються, решта лишається; `intervals` — список цілком; `note: null` чи порожній рядок прибирає примітку.
 */
final class UpdateScheduleExceptionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Перша дата (`YYYY-MM-DD`); нова — не раніше сьогодні. */
            'date_from' => ['sometimes', 'required', 'date_format:Y-m-d'],
            /** Остання дата включно; нова — не раніше сьогодні. */
            'date_to' => ['sometimes', 'required', 'date_format:Y-m-d'],
            /** Режим; зі зміною режиму передайте й відповідні інтервали. */
            'mode' => ['sometimes', 'required', Rule::enum(ExceptionMode::class)],
            /** Примітка, до 200 символів; `null` — без примітки. */
            'note' => ['sometimes', 'nullable', 'string', 'max:'.ScheduleFields::NOTE_MAX, 'regex:'.ScheduleFields::PLAIN_TEXT],
            /** Інтервали цілком (правила режиму — як у створенні). */
            'intervals' => ['sometimes', 'list', 'max:'.ScheduleFields::EXCEPTION_INTERVALS_MAX],
            'intervals.*' => ['array:weekday,start,end,kind'],
            /** День тижня ISO; `null` — кожен день періоду. */
            'intervals.*.weekday' => ['sometimes', 'nullable', 'integer', 'between:1,7'],
            'intervals.*.start' => ['required', 'string', 'regex:'.ScheduleFields::START_TIME],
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

    /**
     * @param  ExceptionMode  $currentMode  режим винятку зараз: від нього тип інтервалів за замовчуванням, якщо режим не змінюється
     */
    public function changes(ExceptionMode $currentMode): ScheduleExceptionChanges
    {
        $mode = $this->has('mode') ? ExceptionMode::from($this->string('mode')->toString()) : null;
        $note = $this->input('note');

        return new ScheduleExceptionChanges(
            dateFrom: $this->has('date_from') ? $this->string('date_from')->toString() : null,
            dateTo: $this->has('date_to') ? $this->string('date_to')->toString() : null,
            mode: $mode,
            note: is_string($note) && trim($note) !== '' ? trim($note) : null,
            clearNote: $this->has('note') && (! is_string($note) || trim($note) === ''),
            intervals: $this->has('intervals') ? ScheduleFields::intervals($this, ($mode ?? $currentMode)->onlyKind() ?? IntervalKind::Work) : null,
        );
    }
}
