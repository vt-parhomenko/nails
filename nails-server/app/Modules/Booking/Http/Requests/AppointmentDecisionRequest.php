<?php

namespace App\Modules\Booking\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/appointments/{id}/{confirm|decline} (арх. 7.4; задача 1.2.5).
 */
final class AppointmentDecisionRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** «Повідомити клієнта» про рішення (зберігається; повідомлення — з етапу 2). */
            'notify_client' => ['nullable', 'boolean'],
        ];
    }
}
