<?php

namespace App\Modules\Tenants\Support;

/**
 * Правила slug тенанта (арх. 4.2): 3–40 символів [a-z0-9-], без дефіса на краях, не із зарезервованих.
 *
 * Ті самі правила закріплено CHECK-обмеженнями tenants_slug_format і tenants_slug_not_reserved (тест звіряє
 * перелік). Новий зарезервований шлях — і сюди, і міграцією в обмеження.
 */
final class TenantSlug
{
    /** Те саме без якорів — для where() маршрутів сторінок. */
    public const string ROUTE_PATTERN = '[a-z0-9][a-z0-9-]{1,38}[a-z0-9]';

    public const string PATTERN = '/^'.self::ROUTE_PATTERN.'$/D';

    /** @var list<string> */
    public const array RESERVED = [
        'api', 'app', 'admin', 'b', 's', 'tg', 'media', 'build', 'up', 'health', 'horizon', 'login',
        'privacy', 'terms', 'help', 'preview', 'webhooks', 'internal', 'sitemap.xml', 'robots.txt', '.well-known',
    ];

    public static function isValid(string $slug): bool
    {
        return preg_match(self::PATTERN, $slug) === 1 && ! in_array($slug, self::RESERVED, true);
    }
}
