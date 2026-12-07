<?php

namespace App\Modules\Clients\Http\Requests;

use App\Modules\Clients\Data\NewClient;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /api/v1/clients (арх. 4.5, 7.4).
 */
final class CreateClientRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Ім'я, як його записує майстер, до 100 символів. */
            'display_name' => ['required', 'string', 'max:'.ClientFields::NAME_MAX, 'regex:'.ClientFields::PLAIN_TEXT],
            /** Український мобільний номер у будь-якому записі (`0671234567`, `+38 067 123 45 67`); зберігається в E.164. Номер іншого клієнта — 422. */
            'phone' => ['nullable', 'string', 'max:'.ClientFields::PHONE_MAX],
            /** Нотатки майстра, до 2000 символів. */
            'notes' => ['nullable', 'string', 'max:'.ClientFields::NOTES_MAX, 'regex:'.ClientFields::NOTES_TEXT],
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

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $validator->errors()->has('display_name') && ClientFields::name($this->string('display_name')->toString()) === '') {
                    $validator->errors()->add('display_name', (string) __('validation.required', ['attribute' => __('clients.attributes.display_name')]));
                }

                ClientFields::validatePhone($validator, $this->input('phone'));
            },
        ];
    }

    public function newClient(): NewClient
    {
        return new NewClient(
            displayName: ClientFields::name($this->string('display_name')->toString()),
            phoneE164: ClientFields::phone($this->input('phone')),
            notes: ClientFields::text($this->input('notes')),
        );
    }
}
