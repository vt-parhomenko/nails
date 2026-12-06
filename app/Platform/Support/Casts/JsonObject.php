<?php

namespace App\Platform\Support\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use JsonException;
use UnexpectedValueException;

/**
 * Каст jsonb-колонки, яка завжди містить JSON-об'єкт (CHECK jsonb_typeof(...) = 'object'): tenants.contacts,
 * tenants.settings, client_consents.evidence, appointment_events.data.
 *
 * Стандартний каст 'array' записує порожній масив як [] — це JSON-масив, і обмеження його відхиляє.
 * Тут верхній рівень завжди об'єкт: [] → {}, а вкладені списки лишаються списками.
 *
 * @implements CastsAttributes<array<string, mixed>, iterable<string, mixed>|object>
 */
final class JsonObject implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        try {
            $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new UnexpectedValueException("Attribute [{$key}] is not valid JSON.", previous: $e);
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new UnexpectedValueException("Attribute [{$key}] is not a JSON object.");
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_iterable($value)) {
            $value = iterator_to_array($value);
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        } else {
            throw new InvalidArgumentException("Attribute [{$key}] must be an object or an associative array.");
        }

        if ($value !== [] && array_is_list($value)) {
            throw new InvalidArgumentException("Attribute [{$key}] must be an associative array, not a list.");
        }

        return json_encode((object) $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
