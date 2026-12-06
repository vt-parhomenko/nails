<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Data\StaffServiceOverride;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /api/v1/staff/{id}/services (арх. 4.3, 6.1, 7.4): послуги майстра цілком. Послуга, якої немає в списку,
 * повертається до типового: майстер виконує її за ціною й тривалістю послуги.
 */
final class StaffServicesRequest extends FormRequest
{
    /** Скільки послуг можна передати за раз. */
    public const int MAX_ITEMS = 500;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Налаштування за послугами; не вказана послуга — типове (виконує за ціною й тривалістю послуги). */
            'services' => ['present', 'list', 'max:'.self::MAX_ITEMS],
            'services.*' => ['array:service_id,is_enabled,price_amount,duration_min'],
            /** Послуга тенанта. */
            'services.*.service_id' => ['required', 'uuid', 'distinct:ignore_case'],
            /** Чи виконує майстер послугу; за замовчуванням так. */
            'services.*.is_enabled' => ['sometimes', 'boolean'],
            /** Ціна майстра в копійках; `null` — як у послузі. */
            'services.*.price_amount' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::PRICE_MAX],
            /** Тривалість майстра в хвилинах; `null` — як у послузі. Основна й комбо — від 1. */
            'services.*.duration_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.ServiceFields::DURATION_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'services' => (string) __('catalog.attributes.services'),
            'services.*.service_id' => (string) __('catalog.attributes.service_id'),
            'services.*.is_enabled' => (string) __('catalog.attributes.is_enabled'),
            'services.*.price_amount' => (string) __('catalog.attributes.price_amount'),
            'services.*.duration_min' => (string) __('catalog.attributes.duration_min'),
        ];
    }

    /**
     * @return list<StaffServiceOverride>
     */
    public function settings(): array
    {
        $settings = [];

        foreach ((array) $this->input('services', []) as $index => $item) {
            $settings[] = new StaffServiceOverride(
                serviceId: strtolower($this->string("services.{$index}.service_id")->toString()),
                isEnabled: $this->boolean("services.{$index}.is_enabled", true),
                priceAmount: self::nullableInt(is_array($item) ? $item['price_amount'] ?? null : null),
                durationMin: self::nullableInt(is_array($item) ? $item['duration_min'] ?? null : null),
            );
        }

        return $settings;
    }

    private static function nullableInt(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
