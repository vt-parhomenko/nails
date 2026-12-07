<?php

namespace App\Modules\Tenants\Support;

/**
 * Inline-скрипт лендінгу (арх. 11.2): лайтбокс портфоліо — resources/views/public/lightbox.js. CSP дозволяє його хешем
 * саме цього вмісту (ContentSecurityPolicy::inlineScript(), задача 1.3.4). Файл малий і лежить у кеші ОС, тож читається
 * на кожен запит лендінгу (без статичного стану: Octane, tests/Arch/TenancyTest.php); сам HTML кешується на edge.
 */
final class LandingScripts
{
    public static function lightbox(): string
    {
        return (string) file_get_contents(resource_path('views/public/lightbox.js'));
    }
}
