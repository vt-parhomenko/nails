<?php

namespace App\Modules\Scheduling\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/public/v1/b/{code}/slots?date (арх. 7.5, 11.5; задача 1.3.3): вікна дня для перенесення запису.
 */
final class AppointmentSlotsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Локальна дата тенанта, `YYYY-MM-DD`. */
            'date' => ['required', 'date_format:Y-m-d'],
        ];
    }

    public function localDate(): string
    {
        return $this->string('date')->toString();
    }
}
