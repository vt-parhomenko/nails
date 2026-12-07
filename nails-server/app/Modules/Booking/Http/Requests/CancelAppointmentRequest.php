<?php

namespace App\Modules\Booking\Http\Requests;

use App\Modules\Booking\Enums\CancelReason;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/v1/appointments/{id}/cancel (арх. 7.4, 8.5.3; задача 1.2.5).
 */
final class CancelAppointmentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Причина: `client_cancelled`, `master_unavailable` або `other` (за замовчуванням). */
            'reason' => ['nullable', Rule::enum(CancelReason::class)->except([CancelReason::Undo])],
            /** «Повідомити клієнта» (зберігається; повідомлення — з етапу 2). */
            'notify_client' => ['nullable', 'boolean'],
        ];
    }

    public function reason(): CancelReason
    {
        $reason = $this->validated('reason');

        return is_string($reason) ? CancelReason::from($reason) : CancelReason::Other;
    }
}
