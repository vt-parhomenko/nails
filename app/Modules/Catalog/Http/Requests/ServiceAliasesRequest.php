<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/services/{id}/aliases (арх. 4.3, 7.4): розмовні назви послуги цілком.
 */
final class ServiceAliasesRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Розмовні назви для голосового агента («манік», «гелька»). Замінює весь список; сервер зводить їх до нижнього регістру й прибирає повтори. */
            'aliases' => ['present', 'list', 'max:'.ServiceFields::ALIASES_MAX],
            'aliases.*' => ['string', 'max:'.ServiceFields::ALIAS_MAX, 'regex:'.ServiceFields::PLAIN_TEXT],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ServiceFields::attributes();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ServiceFields::messages();
    }

    /**
     * @return list<string>
     */
    public function aliases(): array
    {
        return ServiceFields::strings($this->input('aliases'));
    }
}
