<?php

namespace App\Modules\Booking\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * GET /api/v1/clients/{id}/history?per_page&cursor (арх. 7.4).
 */
final class ClientHistoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $maxPerPage = (int) config('api.pagination.max_per_page', 100);

        return [
            /** Розмір сторінки (за замовчуванням 50). */
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$maxPerPage}"],
            /** Курсор наступної сторінки з `meta.next_cursor`. */
            'cursor' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? config('api.pagination.per_page', 50));
    }
}
