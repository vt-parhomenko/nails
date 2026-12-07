<?php

namespace Tests\Support\Isolation;

/**
 * Перевірка відповіді в тестах ізоляції (арх. 5.7, п. 3 і 7): статус із дозволених і жодної позначки іншого тенанта
 * (TenantTables::markers()). Позначки шукаються в сирому тілі, у JSON без екранування юнікоду, в HTML без сутностей
 * і в розкодованому корисному навантаженні JWT (токен підписника Mercure).
 */
final class IsolationCheck
{
    /**
     * @param  list<string>  $foreignMarkers
     * @return list<string> опис порушень; порожній — усе гаразд
     */
    public static function problems(IsolationProbe $probe, int $status, string $body, array $foreignMarkers): array
    {
        $problems = [];
        $name = "{$probe->route} [{$probe->actor}: {$probe->label}]";

        if (! in_array($status, $probe->expect, true)) {
            $problems[] = sprintf('%s: status %d, expected %s: %s', $name, $status, implode('|', $probe->expect), mb_substr($body, 0, 300));
        }

        foreach (self::leaks($body, $foreignMarkers) as $marker) {
            $problems[] = "{$name}: leaks {$marker}";
        }

        return $problems;
    }

    /**
     * @param  list<string>  $markers
     * @return list<string>
     */
    public static function leaks(string $body, array $markers): array
    {
        $haystack = self::haystack($body);

        return array_values(array_filter($markers, fn (string $marker): bool => str_contains($haystack, mb_strtolower($marker))));
    }

    private static function haystack(string $body): string
    {
        $parts = [$body, html_entity_decode($body, ENT_QUOTES | ENT_HTML5)];
        $parts[] = (string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn (array $m): string => (string) mb_chr((int) hexdec($m[1])), $body);

        $decoded = json_decode($body, true);

        if ($decoded !== null) {
            $parts[] = (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (preg_match_all('/eyJ[A-Za-z0-9_-]+\.([A-Za-z0-9_-]+)\.[A-Za-z0-9_-]*/', $body, $jwts) > 0) {
            foreach ($jwts[1] as $payload) {
                $parts[] = (string) base64_decode(strtr($payload, '-_', '+/'), false);
            }
        }

        return mb_strtolower(implode("\n", $parts));
    }
}
