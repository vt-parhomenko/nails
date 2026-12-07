<?php

namespace App\Platform\Http\Requests;

use App\Platform\Support\LocalDateRange;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Запит із періодом from/to — включними датами YYYY-MM-DD у поясі тенанта (арх. 7.1).
 * Підклас задає найдовший період (maxDays) і додає свої правила до periodRules().
 */
abstract class LocalDateRangeRequest extends FormRequest
{
    abstract protected function maxDays(): int;

    /**
     * @return array<string, mixed>
     */
    protected function periodRules(): array
    {
        return [
            /** Перша дата періоду (включно) у поясі тенанта, `YYYY-MM-DD`. */
            'from' => ['required', 'date_format:Y-m-d'],
            /** Остання дата періоду (включно) у поясі тенанта, `YYYY-MM-DD`; для одного дня `to = from`. */
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['from', 'to'])) {
                    return;
                }

                if ($this->dateRange()->days() > $this->maxDays()) {
                    $validator->errors()->add('to', __('validation.custom.to.max_range', ['days' => $this->maxDays()]));
                }
            },
        ];
    }

    public function dateRange(): LocalDateRange
    {
        return LocalDateRange::fromStrings($this->string('from')->toString(), $this->string('to')->toString());
    }
}
