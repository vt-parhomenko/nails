<?php

namespace App\Modules\Clients\Http\Requests;

use App\Modules\Clients\Data\ClientChanges;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PATCH /api/v1/clients/{id} (арх. 4.5, 7.4). Семантика PATCH: передані поля змінюються, решта лишається; null (або
 * порожній рядок) очищає необов'язкове поле. Чорний список і склейка — окремими діями.
 */
final class UpdateClientRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'display_name' => ['sometimes', 'required', 'string', 'max:'.ClientFields::NAME_MAX, 'regex:'.ClientFields::PLAIN_TEXT],
            /** Український мобільний номер; `null` — прибрати. Номер іншого клієнта — 422. */
            'phone' => ['sometimes', 'nullable', 'string', 'max:'.ClientFields::PHONE_MAX],
            /** Нотатки майстра; `null` — прибрати. */
            'notes' => ['sometimes', 'nullable', 'string', 'max:'.ClientFields::NOTES_MAX, 'regex:'.ClientFields::NOTES_TEXT],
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
                if ($this->has('display_name') && ! $validator->errors()->has('display_name')
                    && ClientFields::name($this->string('display_name')->toString()) === '') {
                    $validator->errors()->add('display_name', (string) __('validation.required', ['attribute' => __('clients.attributes.display_name')]));
                }

                if ($this->has('phone')) {
                    ClientFields::validatePhone($validator, $this->input('phone'));
                }
            },
        ];
    }

    public function changes(): ClientChanges
    {
        $attributes = [];

        if ($this->has('display_name')) {
            $attributes['display_name'] = ClientFields::name($this->string('display_name')->toString());
        }

        if ($this->has('phone')) {
            $attributes['phone_e164'] = ClientFields::phone($this->input('phone'));
        }

        if ($this->has('notes')) {
            $attributes['notes'] = ClientFields::text($this->input('notes'));
        }

        return new ClientChanges($attributes);
    }
}
