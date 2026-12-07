<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Data\StaffChanges;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PATCH /api/v1/staff/{id} (арх. 4.2, 7.4). Семантика PATCH: передані поля змінюються, решта лишається; null (або
 * порожній рядок) очищає необов'язкове поле.
 */
final class UpdateStaffRequest extends FormRequest
{
    /** Ім'я — один рядок без керівних символів. */
    private const string PLAIN_TEXT = '/^[^\p{Cc}]*$/u';

    /** Опис — простий текст: можна переноси рядків і табуляцію. */
    private const string BIO_TEXT = '/^(?:[^\p{Cc}]|[\r\n\t])*$/u';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /** Ім'я майстра, як його бачать клієнти, до 100 символів. */
            'display_name' => ['sometimes', 'required', 'string', 'max:100', 'regex:'.self::PLAIN_TEXT],
            /** Кілька слів про майстра, до 1000 символів; `null` — без опису. */
            'bio' => ['sometimes', 'nullable', 'string', 'max:1000', 'regex:'.self::BIO_TEXT],
            /** Колір майстра в календарі, `#rrggbb`; `null` — без кольору. */
            'color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            /** Порядок у списках і в призначенні «будь-якого майстра» (менше — раніше). */
            'position' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            /** Приймає онлайн-запис від клієнтів (майстер записати може й без цього). */
            'is_bookable' => ['sometimes', 'required', 'boolean'],
            /** Працює в студії: неактивний не приймає записів і не входить у застосунок. Себе й останнього активного майстра вимкнути не можна. */
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];

        foreach (['display_name', 'bio', 'color', 'position', 'is_bookable', 'is_active'] as $field) {
            $names[$field] = (string) __("tenants.attributes.staff_{$field}");
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'display_name.regex' => (string) __('tenants.plain_text'),
            'color.regex' => (string) __('tenants.staff_color_invalid'),
        ];
    }

    public function changes(): StaffChanges
    {
        $attributes = [];

        if ($this->has('display_name')) {
            $attributes['display_name'] = trim((string) preg_replace('/\s+/u', ' ', $this->string('display_name')->toString()));
        }

        if ($this->has('bio')) {
            $bio = trim($this->string('bio')->toString());
            $attributes['bio'] = $bio === '' ? null : $bio;
        }

        if ($this->has('color')) {
            $color = $this->input('color');
            $attributes['color'] = is_string($color) && $color !== '' ? strtolower($color) : null;
        }

        if ($this->has('position')) {
            $attributes['position'] = $this->integer('position');
        }

        foreach (['is_bookable', 'is_active'] as $flag) {
            if ($this->has($flag)) {
                $attributes[$flag] = $this->boolean($flag);
            }
        }

        return new StaffChanges($attributes);
    }
}
