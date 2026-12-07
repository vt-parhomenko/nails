<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Support\AliasNormalizer;

/**
 * Спільне для запитів послуг (арх. 7.4): межі значень, нормалізація введеного й назви полів у повідомленнях.
 * Самі правила кожен запит пише у своєму rules(): з коментарів до них генерується опис полів в OpenAPI.
 */
final class ServiceFields
{
    /** Назва й розмовні назви — один рядок без керівних символів. */
    public const string PLAIN_TEXT = '/^[^\p{Cc}]*$/u';

    /** Опис — простий текст: можна переноси рядків і табуляцію, інших керівних символів — ні. */
    public const string DESCRIPTION_TEXT = '/^(?:[^\p{Cc}]|[\r\n\t])*$/u';

    public const int NAME_MAX = 100;

    public const int DESCRIPTION_MAX = 1000;

    /** Найдовша послуга, хв (12 год). */
    public const int DURATION_MAX = 720;

    /** Найбільша ціна, копійок (1 000 000 ₴). */
    public const int PRICE_MAX = 100_000_000;

    /** Найдовша перерва до чи після послуги, хв. */
    public const int BUFFER_MAX = 240;

    public const int POSITION_MAX = 100_000;

    public const int COMBO_ITEMS_MAX = 20;

    public const int ADDONS_MAX = 30;

    public const int ALIASES_MAX = 20;

    public const int ALIAS_MAX = AliasNormalizer::MAX_LENGTH;

    /**
     * Назви полів у повідомленнях валідації.
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = [];

        foreach ([
            'name', 'description', 'kind', 'catalog_service_id', 'catalog_category_id', 'duration_min', 'price_amount',
            'price_is_from', 'buffer_before_min', 'buffer_after_min', 'is_bookable_online', 'is_active', 'position',
            'combo_item_ids', 'addon_ids', 'aliases',
        ] as $field) {
            $names[$field] = (string) __("catalog.attributes.{$field}");
        }

        $names['combo_item_ids.*'] = $names['combo_item_ids'];
        $names['addon_ids.*'] = $names['addon_ids'];
        $names['aliases.*'] = $names['aliases'];

        return $names;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'name.regex' => (string) __('catalog.plain_text'),
            'aliases.*.regex' => (string) __('catalog.plain_text'),
            'description.regex' => (string) __('catalog.description_text'),
        ];
    }

    /**
     * Ідентифікатори зі списку в нижньому регістрі (так їх повертає PostgreSQL), без нерядкових значень.
     *
     * @return list<string>
     */
    public static function ids(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        return array_values(array_map(strtolower(...), array_filter($values, is_string(...))));
    }

    public static function id(mixed $value): ?string
    {
        return is_string($value) ? strtolower($value) : null;
    }

    /**
     * @return list<string>
     */
    public static function strings(mixed $values): array
    {
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }
}
