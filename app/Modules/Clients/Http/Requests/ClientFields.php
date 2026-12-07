<?php

namespace App\Modules\Clients\Http\Requests;

use App\Platform\Support\PhoneNumber;
use Illuminate\Validation\Validator;

/**
 * Спільне для запитів клієнтів (арх. 7.4): межі значень, нормалізація введеного й назви полів у повідомленнях.
 * Самі правила кожен запит пише у своєму rules(): з коментарів до них генерується опис полів в OpenAPI.
 */
final class ClientFields
{
    /** Ім'я — один рядок без керівних символів. */
    public const string PLAIN_TEXT = '/^[^\p{Cc}]*$/u';

    /** Нотатки — простий текст: можна переноси рядків і табуляцію, інших керівних символів — ні. */
    public const string NOTES_TEXT = '/^(?:[^\p{Cc}]|[\r\n\t])*$/u';

    public const int NAME_MAX = 100;

    public const int NOTES_MAX = 2000;

    public const int REASON_MAX = 500;

    public const int PHONE_MAX = 32;

    public const int QUERY_MAX = 100;

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = [];

        foreach (['display_name', 'phone', 'notes', 'reason', 'q', 'from_client_id', 'into_client_id', 'client_id'] as $field) {
            $names[$field] = (string) __("clients.attributes.{$field}");
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'display_name.regex' => (string) __('clients.plain_text'),
            'reason.regex' => (string) __('clients.notes_text'),
            'notes.regex' => (string) __('clients.notes_text'),
        ];
    }

    /**
     * Телефон — український мобільний (як у записі, правило phone:UA,mobile); порожній рядок — без телефону.
     */
    public static function validatePhone(Validator $validator, mixed $phone): void
    {
        if ($validator->errors()->has('phone') || $phone === null || $phone === '') {
            return;
        }

        if (! is_string($phone) || PhoneNumber::normalizeUaMobile($phone) === null) {
            $validator->errors()->add('phone', (string) __('clients.phone_ua_mobile'));
        }
    }

    public static function phone(mixed $phone): ?string
    {
        return is_string($phone) && $phone !== '' ? PhoneNumber::normalizeUaMobile($phone) : null;
    }

    /** Ім'я без зайвих пробілів. */
    public static function name(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /** Текст без пробілів на краях; порожній — null. */
    public static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
