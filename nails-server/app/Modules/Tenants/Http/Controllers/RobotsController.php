<?php

namespace App\Modules\Tenants\Http\Controllers;

use Illuminate\Http\Response;

/**
 * GET /robots.txt (арх. 11.3, 11.7; задача 1.3.4): карта сайту з опублікованими лендінгами на домені PUBLIC_BASE_URL і
 * заборона обходу API. Сторінки керування записом /b/{code} тут не закриваються: їх і так не видно пошуковикам
 * (посилання ніде не публікуються), а X-Robots-Tag: noindex на них пошуковик побачить, лише якщо обхід дозволено.
 * Кешується на edge.
 */
final class RobotsController
{
    public function __invoke(): Response
    {
        $sitemap = rtrim((string) config('app.public_url'), '/').'/sitemap.xml';

        return response(implode("\n", [
            'User-agent: *',
            'Disallow: /api/',
            '',
            'Sitemap: '.$sitemap,
            '',
        ]), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
