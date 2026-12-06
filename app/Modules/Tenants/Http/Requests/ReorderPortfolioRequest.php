<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Actions\AddPortfolioItem;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/portfolio/order (арх. 7.4): усі фото портфоліо в новому порядку.
 */
final class ReorderPortfolioRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** id усіх фото портфоліо в новому порядку, кожне один раз. */
            'ids' => ['present', 'array', 'max:'.AddPortfolioItem::LIMIT],
            'ids.*' => ['uuid', 'distinct'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['ids' => (string) __('tenants.attributes.ids')];
    }

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = $this->validated('ids');

        return array_values(array_map(static fn (mixed $id): string => strtolower((string) $id), is_array($ids) ? $ids : []));
    }
}
