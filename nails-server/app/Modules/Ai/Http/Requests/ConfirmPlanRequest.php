<?php

namespace App\Modules\Ai\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/agent/plans/{id}/confirm (арх. 8.5.4; задача 1.5.6): версія картки, яку бачив майстер, і пункти, які він
 * підтверджує (без item_seqs — усі увімкнені). Заголовок Idempotency-Key обов'язковий (арх. 7.8).
 */
final class ConfirmPlanRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Версія картки (`card.version`). */
            'version' => ['required', 'integer', 'min:1'],
            /** Підтверджені пункти (`items[].seq`); без поля — усі увімкнені. */
            'item_seqs' => ['nullable', 'array', 'max:200'],
            'item_seqs.*' => ['integer', 'min:1', 'max:200'],
        ];
    }

    /**
     * @return list<int>|null
     */
    public function seqs(): ?array
    {
        $seqs = $this->validated('item_seqs');

        return is_array($seqs) ? array_values(array_map('intval', $seqs)) : null;
    }
}
