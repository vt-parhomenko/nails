<?php

namespace App\Platform\Support\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Каст одновимірного масиву PostgreSQL text[] (наприклад, catalog_services.synonyms) у list<string> і назад.
 *
 * PDO повертає масив як літерал '{a,"b c","d\"e"}'. Елементи NULL не підтримуються: колонки, що
 * використовують каст, забороняють їх CHECK-обмеженням.
 *
 * @implements CastsAttributes<list<string>, mixed>
 */
final class PostgresTextArray implements CastsAttributes
{
    /**
     * @param  array<string, mixed>  $attributes
     * @return list<string>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw new UnexpectedValueException("Attribute [{$key}] is not a PostgreSQL array literal.");
        }

        return self::parse($value);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_iterable($value)) {
            throw new InvalidArgumentException("Attribute [{$key}] must be a list of strings.");
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_string($item)) {
                throw new InvalidArgumentException("Attribute [{$key}] must contain only strings.");
            }

            $items[] = $item;
        }

        return self::format($items);
    }

    /**
     * @return list<string>
     */
    public static function parse(string $literal): array
    {
        if (strlen($literal) < 2 || $literal[0] !== '{' || $literal[strlen($literal) - 1] !== '}') {
            throw new UnexpectedValueException('Not a one-dimensional PostgreSQL array literal.');
        }

        // Роздільники ASCII, а байти продовження UTF-8 ніколи з ними не збігаються, тож можна йти побайтово.
        $body = substr($literal, 1, -1);
        $length = strlen($body);
        $items = [];
        $i = 0;

        while ($i < $length) {
            if ($body[$i] === '"') {
                $item = '';

                for ($i++; $i < $length && $body[$i] !== '"'; $i++) {
                    if ($body[$i] === '\\') {
                        $i++;
                    }

                    $item .= $body[$i] ?? '';
                }

                if ($i >= $length) {
                    throw new UnexpectedValueException('Unterminated quoted element in a PostgreSQL array literal.');
                }

                $i++;
            } else {
                $end = strpos($body, ',', $i);
                $end = $end === false ? $length : $end;
                $item = substr($body, $i, $end - $i);
                $i = $end;

                if ($item === '' || strcasecmp($item, 'NULL') === 0 || strpbrk($item, '{}"\\') !== false) {
                    throw new UnexpectedValueException('NULL or nested elements are not supported in text[] attributes.');
                }
            }

            $items[] = $item;

            if ($i < $length) {
                if ($body[$i] !== ',') {
                    throw new UnexpectedValueException('Malformed PostgreSQL array literal.');
                }

                $i++;

                if ($i === $length) {
                    throw new UnexpectedValueException('Malformed PostgreSQL array literal.');
                }
            }
        }

        return $items;
    }

    /**
     * @param  list<string>  $items
     */
    public static function format(array $items): string
    {
        $quoted = array_map(
            static fn (string $item): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $item).'"',
            $items,
        );

        return '{'.implode(',', $quoted).'}';
    }
}
