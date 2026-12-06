<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Data\ServiceChanges;
use App\Modules\Catalog\Enums\ServiceKind;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * PATCH /api/v1/services/{id} (арх. 4.3, 7.4). Семантика PATCH: передані поля змінюються, решта лишається; null (або
 * порожній рядок) очищає необов'язкове поле. Тип можна передати, але лише той самий. Склад комбо, додаткові
 * й розмовні назви змінюються окремими PUT: тут вони відхиляються, а не мовчки ігноруються.
 */
final class UpdateServiceRequest extends FormRequest
{
    private const array SCALARS = [
        'name', 'description', 'kind', 'catalog_service_id', 'catalog_category_id', 'duration_min', 'price_amount',
        'price_is_from', 'buffer_before_min', 'buffer_after_min', 'is_bookable_online', 'is_active', 'position',
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Позиція довідника; `null` — відв'язати (послуга стає своєю, категорія лишається). Прибрану з довідника позицію не обрати, але наявна послуга з нею працює далі. */
            'catalog_service_id' => ['sometimes', 'nullable', 'uuid'],
            /** Категорія своєї послуги; `null` — група «Інше». Для послуги з довідника категорію визначає довідник. */
            'catalog_category_id' => ['sometimes', 'nullable', 'uuid'],
            /** Тип не змінюється: можна передати лише поточний. */
            'kind' => ['sometimes', 'required', Rule::enum(ServiceKind::class)],
            'name' => ['sometimes', 'required', 'string', 'max:'.ServiceFields::NAME_MAX, 'regex:'.ServiceFields::PLAIN_TEXT],
            /** Опис, до 1000 символів; `null` — без опису. */
            'description' => ['sometimes', 'nullable', 'string', 'max:'.ServiceFields::DESCRIPTION_MAX, 'regex:'.ServiceFields::DESCRIPTION_TEXT],
            /** Тривалість у хвилинах: основна й комбо — від 1, додаткова — від 0. */
            'duration_min' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.ServiceFields::DURATION_MAX],
            /** Ціна в копійках. */
            'price_amount' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.ServiceFields::PRICE_MAX],
            'price_is_from' => ['sometimes', 'required', 'boolean'],
            /** Перерва до послуги, хв; `null` — з правил запису. */
            'buffer_before_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::BUFFER_MAX],
            /** Перерва після послуги, хв; `null` — з правил запису. */
            'buffer_after_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::BUFFER_MAX],
            'is_bookable_online' => ['sometimes', 'required', 'boolean'],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'position' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.ServiceFields::POSITION_MAX],
            /** Змінюється через `PUT /services/{id}/combo-items`. */
            'combo_item_ids' => ['missing'],
            /** Змінюється через `PUT /services/{id}/addons`. */
            'addon_ids' => ['missing'],
            /** Змінюється через `PUT /services/{id}/aliases`. */
            'aliases' => ['missing'],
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
        return [
            ...ServiceFields::messages(),
            '*.missing' => (string) __('catalog.use_put'),
        ];
    }

    public function changes(): ServiceChanges
    {
        $attributes = [];

        foreach (self::SCALARS as $key) {
            if (! $this->has($key)) {
                continue;
            }

            $value = $this->input($key);

            $attributes[$key] = match ($key) {
                'name', 'kind' => $this->string($key)->toString(),
                'description' => is_string($value) ? $value : null,
                'catalog_service_id', 'catalog_category_id' => ServiceFields::id($value),
                'price_is_from', 'is_bookable_online', 'is_active' => $this->boolean($key),
                default => $value === null ? null : $this->integer($key),
            };
        }

        return new ServiceChanges($attributes);
    }
}
