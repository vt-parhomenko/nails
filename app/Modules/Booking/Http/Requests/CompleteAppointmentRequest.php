<?php

namespace App\Modules\Booking\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/appointments/{id}/complete (арх. 7.4; задача 1.2.5).
 */
final class CompleteAppointmentRequest extends FormRequest
{
    /** Найбільша фактична сума, копійки (1 000 000 ₴): захист від помилки введення. */
    public const int MAX_PRICE_AMOUNT = 100_000_000;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Фактична сума в копійках; без неї — сума запису. */
            'final_price_amount' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_PRICE_AMOUNT],
        ];
    }

    public function finalPriceAmount(): ?int
    {
        $price = $this->validated('final_price_amount');

        return $price === null ? null : (int) $price;
    }
}
