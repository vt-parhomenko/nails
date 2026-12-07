<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/services/{id}/addons (арх. 4.3, 7.4): додаткові послуги до основної чи комбо цілком.
 */
final class ServiceAddonsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Додаткові послуги, які клієнт може обрати до цієї, у порядку показу. Замінює весь список; `[]` — без додаткових. */
            'addon_ids' => ['present', 'list', 'max:'.ServiceFields::ADDONS_MAX],
            'addon_ids.*' => ['uuid', 'distinct:ignore_case'],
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
     * @return list<string>
     */
    public function addonIds(): array
    {
        return ServiceFields::ids($this->input('addon_ids'));
    }
}
