<?php

namespace App\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * secret.url — адреса з секретом у шляху: керування записом /b/{code} і його API (арх. 11.3, 11.5; задача 1.3.3).
 * На будь-якій відповіді маршруту, з будь-яким методом і статусом (зокрема 404 невідомого коду й 429):
 *
 * - Cache-Control: no-store, private — ні браузер, ні edge не зберігають сторінку із записом (як no.store);
 * - Referrer-Policy: no-referrer — переходи й запити зі сторінки не несуть її адресу (з кодом) у Referer:
 *   ні стороннім сайтам (Instagram, карта), ні в журнали;
 * - X-Robots-Tag: noindex, nofollow — пошуковики не індексують посилання, навіть якщо воно десь опублікувалося.
 *
 * Пріоритет у bootstrap/app.php робить middleware найзовнішнім у маршруті, як no.store.
 */
final class ProtectSecretUrl
{
    public const string ROBOTS = 'noindex, nofollow';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', PreventCaching::VALUE);
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', self::ROBOTS);

        return $response;
    }
}
