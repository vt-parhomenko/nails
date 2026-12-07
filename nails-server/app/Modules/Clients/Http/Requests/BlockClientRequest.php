<?php

namespace App\Modules\Clients\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/clients/{id}/block (арх. 4.5, 7.4).
 */
final class BlockClientRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Причина для себе, до 500 символів; клієнт її не бачить. */
            'reason' => ['nullable', 'string', 'max:'.ClientFields::REASON_MAX, 'regex:'.ClientFields::NOTES_TEXT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ClientFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ClientFields::messages();
    }

    public function reason(): ?string
    {
        return ClientFields::text($this->input('reason'));
    }
}
