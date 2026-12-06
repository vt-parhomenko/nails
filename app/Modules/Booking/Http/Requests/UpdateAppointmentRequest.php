<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Data\AppointmentChanges;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/appointments/{id} (арх. 7.4; задача 1.2.5): передані поля змінюються, решта лишається.
 */
final class UpdateAppointmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Нотатка майстра; `null` чи порожній рядок — прибрати. */
            'staff_note' => ['sometimes', 'nullable', 'string', 'max:'.CreateAppointmentRequest::STAFF_NOTE_MAX],
            /** Фактична сума виконаного запису в копійках (лише для `completed`). */
            'final_price_amount' => ['sometimes', 'integer', 'min:0', 'max:'.CompleteAppointmentRequest::MAX_PRICE_AMOUNT],
        ];
    }

    public function changes(): AppointmentChanges
    {
        $validated = $this->validated();
        $note = $validated['staff_note'] ?? null;

        return new AppointmentChanges(
            staffNoteSet: array_key_exists('staff_note', $validated),
            staffNote: is_string($note) && trim($note) !== '' ? trim($note) : null,
            finalPriceSet: array_key_exists('final_price_amount', $validated),
            finalPriceAmount: isset($validated['final_price_amount']) ? (int) $validated['final_price_amount'] : null,
        );
    }
}
