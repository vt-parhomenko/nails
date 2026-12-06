<?php

namespace Tests\Support\OpenApi;

use LogicException;
use stdClass;

/**
 * Звірка справжніх відповідей API з закоміченим контрактом openapi/openapi.json (критерій 3 розділу 1 плану). CI-джоб
 * openapi лише порівнює згенерований файл із закоміченим, тож хибно виведений Scramble тип (`const: 0` замість цілого,
 * рядок замість булевого, неописане розширення problem, незадокументований статус) проходить непомітно — цей валідатор
 * ловить такі розбіжності на відповідях, які віддає сам застосунок.
 *
 * Підтримано підмножину JSON Schema 2020-12, яку генерує Scramble: $ref, type (зокрема з "null"), properties,
 * required, additionalProperties, items, anyOf/oneOf/allOf, enum, const. Формати й обмеження рядків не перевіряються.
 * Строго: ключ, якого немає в описаних properties об'єкта (без additionalProperties), — теж розбіжність.
 */
final class OpenApiContract
{
    /** @var array<string, mixed>|null */
    private static ?array $document = null;

    /**
     * Розбіжності відповіді маршруту з контрактом; порожній список — відповідає.
     *
     * @param  string  $route  «МЕТОД шлях маршруту Laravel» з параметрами {}: `POST api/v1/client-merges/{}/revert`
     * @return list<string>
     */
    public static function problems(string $route, int $status, ?string $contentType, string $body): array
    {
        [$method, $uri] = explode(' ', $route, 2);
        $operation = self::operation(strtolower($method), $uri);

        if ($operation === null) {
            return ["{$route}: немає в openapi.json"];
        }

        $responses = (array) ($operation['responses'] ?? []);
        $response = isset($responses[(string) $status]) ? self::resolve($responses[(string) $status]) : null;

        if ($response === null) {
            return ["{$route} {$status}: статус не описано (є: ".implode(', ', array_keys($responses)).')'];
        }

        $content = (array) ($response['content'] ?? []);

        if ($content === []) {
            return trim($body) === '' ? [] : ["{$route} {$status}: тіло є, а в контракті — ні"];
        }

        $type = strtolower(trim(explode(';', (string) $contentType)[0]));

        if (! isset($content[$type]) || ! is_array($content[$type])) {
            return ["{$route} {$status}: тип {$type}, а в контракті — ".implode(', ', array_keys($content))];
        }

        $schema = $content[$type]['schema'] ?? null;

        if (! is_array($schema)) {
            return [];
        }

        $value = json_decode($body, false, flags: JSON_THROW_ON_ERROR);

        return array_map(
            static fn (string $problem): string => "{$route} {$status}: {$problem}",
            self::check($value, $schema, '$'),
        );
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function check(mixed $value, array $schema, string $at): array
    {
        $schema = self::resolve($schema);
        $problems = [];

        foreach ((array) ($schema['allOf'] ?? []) as $part) {
            array_push($problems, ...self::check($value, (array) $part, $at));
        }

        foreach (['anyOf', 'oneOf'] as $keyword) {
            if (! isset($schema[$keyword])) {
                continue;
            }

            $branches = array_map(fn (mixed $branch): array => self::check($value, (array) $branch, $at), (array) $schema[$keyword]);

            if (! in_array([], $branches, true)) {
                // Найближча гілка — з найменшою кількістю розбіжностей.
                usort($branches, static fn (array $a, array $b): int => count($a) <=> count($b));
                array_push($problems, ...$branches[0]);
            }
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $problems[] = "{$at}: ".self::show($value).' замість const '.self::show($schema['const']);
        }

        if (isset($schema['enum']) && ! in_array($value, (array) $schema['enum'], true)) {
            $problems[] = "{$at}: ".self::show($value).' не з enum';
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];

            if (! in_array(self::jsonType($value), $types, true) && ! (in_array('number', $types, true) && is_int($value))) {
                return [...$problems, "{$at}: ".self::jsonType($value).' замість '.implode('|', $types)];
            }
        }

        if ($value instanceof stdClass) {
            array_push($problems, ...self::checkObject($value, $schema, $at));
        } elseif (is_array($value) && isset($schema['items']) && is_array($schema['items'])) {
            foreach ($value as $index => $item) {
                array_push($problems, ...self::check($item, $schema['items'], "{$at}[{$index}]"));
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function checkObject(stdClass $value, array $schema, string $at): array
    {
        $problems = [];
        $properties = (array) ($schema['properties'] ?? []);
        $additional = $schema['additionalProperties'] ?? null;

        foreach ((array) ($schema['required'] ?? []) as $key) {
            if (! property_exists($value, (string) $key)) {
                $problems[] = "{$at}.{$key}: обов'язкового ключа немає";
            }
        }

        foreach (get_object_vars($value) as $key => $item) {
            if (isset($properties[$key]) && is_array($properties[$key])) {
                array_push($problems, ...self::check($item, $properties[$key], "{$at}.{$key}"));
            } elseif (is_array($additional)) {
                array_push($problems, ...self::check($item, $additional, "{$at}.{$key}"));
            } elseif ($additional === false || ($additional === null && $properties !== [])) {
                $problems[] = "{$at}.{$key}: ключа немає в контракті";
            }
        }

        return $problems;
    }

    /**
     * Операція контракту для методу й шляху Laravel (`api/v1/staff/{}`): шляхи openapi.json — без префікса `api`
     * (він у servers), параметри порівнюються без назв.
     *
     * @return array<string, mixed>|null
     */
    private static function operation(string $method, string $uri): ?array
    {
        $wanted = preg_replace('#^api/#', '/', $uri);

        foreach ((array) (self::document()['paths'] ?? []) as $path => $operations) {
            if (preg_replace('/\{[^}]+\}/', '{}', (string) $path) === $wanted && is_array($operations) && isset($operations[$method])) {
                return (array) $operations[$method];
            }
        }

        return null;
    }

    /**
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function resolve(array $schema): array
    {
        for ($depth = 0; isset($schema['$ref']) && is_string($schema['$ref']); $depth++) {
            if ($depth > 20) {
                throw new LogicException("Circular \$ref {$schema['$ref']} in openapi.json.");
            }

            $target = self::document();

            foreach (explode('/', substr($schema['$ref'], 2)) as $segment) {
                $target = is_array($target) ? ($target[$segment] ?? null) : null;
            }

            $schema = is_array($target) ? $target : throw new LogicException("Unknown \$ref {$schema['$ref']} in openapi.json.");
        }

        /** @var array<string, mixed> */
        return $schema;
    }

    /** @return array<string, mixed> */
    private static function document(): array
    {
        /** @var array<string, mixed> */
        return self::$document ??= json_decode((string) file_get_contents(base_path('openapi/openapi.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function jsonType(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
    }

    private static function show(mixed $value): string
    {
        return mb_strimwidth((string) json_encode($value, JSON_UNESCAPED_UNICODE), 0, 60, '…');
    }
}
