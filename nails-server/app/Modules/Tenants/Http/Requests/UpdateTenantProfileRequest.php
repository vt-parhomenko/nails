<?php

namespace App\Modules\Tenants\Http\Requests;

use App\Modules\Tenants\Data\TenantProfileChanges;
use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\TenantMode;
use App\Modules\Tenants\Support\InstagramUsername;
use App\Modules\Tenants\Support\TenantSlug;
use App\Modules\Tenants\Support\ViberLink;
use App\Platform\Support\PhoneNumber;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * PATCH /api/v1/tenant (арх. 7.4). Семантика PATCH: передані поля змінюються, решта лишається; null (або порожній
 * рядок) очищає необов'язкове поле. Контакти — так само за ключами. show_in_catalog та інші службові поля
 * ігноруються. Пробіли на краях рядків прибирає TrimStrings.
 */
final class UpdateTenantProfileRequest extends FormRequest
{
    /** Простий текст: без керівних символів (переносів рядка, табуляції). */
    public const string PLAIN_TEXT = '/^[^\p{Cc}]*$/u';

    private const array CONTACT_KEYS = ['phone_public', 'instagram_username', 'viber_url'];

    protected function prepareForValidation(): void
    {
        $slug = $this->input('slug');

        if (is_string($slug)) {
            $this->merge(['slug' => strtolower(trim($slug))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            /**
             * Адреса сторінок `example.ua/{slug}`: 3–40 символів, малі латинські літери, цифри й дефіс (не на краях).
             * Стара адреса й далі веде на нову (301); зайнята іншим майстром — 422.
             */
            'slug' => ['sometimes', 'required', 'string', 'regex:'.TenantSlug::PATTERN, Rule::notIn(TenantSlug::RESERVED)],
            /** Назва майстра чи студії: на сторінках, у «Поділитись» і в підписі QR. */
            'name' => ['sometimes', 'required', 'string', 'max:100', 'regex:'.self::PLAIN_TEXT],
            /** Режим: `solo` — один майстер, `studio` — кілька. «Соло» не ввімкнути, поки активних майстрів більше одного. */
            'mode' => ['sometimes', 'required', Rule::enum(TenantMode::class)],
            /** Місто, до 100 символів; `null` — не вказувати. */
            'city' => ['sometimes', 'nullable', 'string', 'max:100', 'regex:'.self::PLAIN_TEXT],
            /** Адреса, до 200 символів; `null` — не вказувати. */
            'address' => ['sometimes', 'nullable', 'string', 'max:200', 'regex:'.self::PLAIN_TEXT],
            /** Як показувати адресу клієнтам: `exact` — точно, `district` — лише район. */
            'address_precision' => ['sometimes', 'required', Rule::enum(AddressPrecision::class)],
            /** Широта точки на карті; лише разом із `lng`, обидві `null` — без карти. */
            'lat' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            /** Довгота точки на карті; лише разом із `lat`. */
            'lng' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            /** Публічні контакти: передані ключі змінюються, `null` прибирає контакт. */
            'contacts' => ['sometimes', 'array:'.implode(',', self::CONTACT_KEYS)],
            /** Публічний телефон: український номер у будь-якому записі, зберігається в E.164. */
            'contacts.phone_public' => ['nullable', 'string', 'max:32'],
            /** Instagram: ім'я (`olena.nails`, `@olena.nails`) або посилання на профіль (`instagram.com/olena.nails`). */
            'contacts.instagram_username' => ['nullable', 'string', 'max:255'],
            /** Viber: посилання з Viber (`viber://…`, `https://…`) або номер телефону (стане `viber://chat?number=%2B380…`). */
            'contacts.viber_url' => ['nullable', 'string', 'max:'.ViberLink::MAX_LENGTH],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'slug' => (string) __('tenants.attributes.slug'),
            'name' => (string) __('tenants.attributes.name'),
            'mode' => (string) __('tenants.attributes.mode'),
            'city' => (string) __('tenants.attributes.city'),
            'address' => (string) __('tenants.attributes.address'),
            'address_precision' => (string) __('tenants.attributes.address_precision'),
            'lat' => (string) __('tenants.attributes.lat'),
            'lng' => (string) __('tenants.attributes.lng'),
            'contacts' => (string) __('tenants.attributes.contacts'),
            'contacts.phone_public' => (string) __('tenants.attributes.phone_public'),
            'contacts.instagram_username' => (string) __('tenants.attributes.instagram_username'),
            'contacts.viber_url' => (string) __('tenants.attributes.viber_url'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        // Точні ключі — перед шаблоном: Laravel бере перше повідомлення, що підходить.
        return [
            'slug.regex' => (string) __('tenants.slug_format'),
            'slug.not_in' => (string) __('tenants.slug_reserved'),
            '*.regex' => (string) __('tenants.plain_text'),
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateCoordinates($validator);

                $contacts = $this->contactsInput();
                $checks = [
                    'phone_public' => [fn (string $v): ?string => PhoneNumber::normalizeUa($v), 'tenants.phone_public_invalid'],
                    'instagram_username' => [InstagramUsername::fromInput(...), 'tenants.instagram_invalid'],
                    'viber_url' => [ViberLink::fromInput(...), 'tenants.viber_invalid'],
                ];

                foreach ($checks as $key => [$normalize, $message]) {
                    $value = $contacts[$key] ?? null;

                    if (is_string($value) && ! $validator->errors()->has("contacts.{$key}") && $normalize($value) === null) {
                        $validator->errors()->add("contacts.{$key}", (string) __($message));
                    }
                }
            },
        ];
    }

    public function changes(): TenantProfileChanges
    {
        $attributes = [];

        foreach (['slug', 'name', 'city', 'address'] as $key) {
            if ($this->has($key)) {
                $value = $this->input($key);
                $attributes[$key] = is_string($value) ? $value : null;
            }
        }

        if ($this->has('mode')) {
            $attributes['mode'] = TenantMode::from($this->string('mode')->toString());
        }

        if ($this->has('address_precision')) {
            $attributes['address_precision'] = AddressPrecision::from($this->string('address_precision')->toString());
        }

        if ($this->has('lat')) {
            $attributes['lat'] = self::coordinate($this->input('lat'));
            $attributes['lng'] = self::coordinate($this->input('lng'));
        }

        $contacts = [];

        foreach ($this->contactsInput() as $key => $value) {
            $contacts[$key] = ! is_string($value) ? null : match ($key) {
                'phone_public' => PhoneNumber::normalizeUa($value),
                'instagram_username' => InstagramUsername::fromInput($value),
                'viber_url' => ViberLink::fromInput($value),
            };
        }

        /** @var array{slug?: string, name?: string, mode?: TenantMode, city?: string|null, address?: string|null, address_precision?: AddressPrecision, lat?: string|null, lng?: string|null} $attributes */
        return new TenantProfileChanges($attributes, $contacts);
    }

    /**
     * Координати лише парою: обидві числа або обидві null (CHECK tenants_coordinates).
     */
    private function validateCoordinates(Validator $validator): void
    {
        if (! $this->has('lat') && ! $this->has('lng')) {
            return;
        }

        $lat = $this->input('lat');
        $lng = $this->input('lng');

        if ($this->has('lat') !== $this->has('lng') || ($lat === null) !== ($lng === null)) {
            $field = $this->has('lat') && $lat !== null ? 'lng' : 'lat';

            if (! $validator->errors()->has($field)) {
                $validator->errors()->add($field, (string) __('tenants.coordinates_pair'));
            }
        }
    }

    /**
     * Передані ключі контактів (відомі; невідомі відхиляє правило array:…).
     *
     * @return array<'phone_public'|'instagram_username'|'viber_url', mixed>
     */
    private function contactsInput(): array
    {
        $contacts = $this->input('contacts');

        if (! is_array($contacts)) {
            return [];
        }

        $known = [];

        foreach (self::CONTACT_KEYS as $key) {
            if (array_key_exists($key, $contacts)) {
                $known[$key] = $contacts[$key];
            }
        }

        return $known;
    }

    private static function coordinate(mixed $value): ?string
    {
        return is_numeric($value) ? number_format((float) $value, 6, '.', '') : null;
    }
}
