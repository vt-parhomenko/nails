<?php

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/services/{id}/combo-items (арх. 4.3, 7.4): склад комбо цілком, у порядку показу.
 */
final class ComboItemsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Складові комбо (щонайменше дві): основні чи додаткові послуги, у порядку показу. Замінює весь склад. */
            'combo_item_ids' => ['present', 'list', 'min:2', 'max:'.ServiceFields::COMBO_ITEMS_MAX],
            'combo_item_ids.*' => ['uuid', 'distinct:ignore_case'],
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
    public function itemIds(): array
    {
        return ServiceFields::ids($this->input('combo_item_ids'));
    }
}
