<?php

namespace App\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * no.store — Cache-Control: no-store на будь-якій відповіді маршруту, з будь-яким методом і статусом (арх. 7.13).
 *
 * Стандартний cache.headers (SetCacheHeaders) діє лише на GET і HEAD і лише на відповіді, що пройшли крізь нього,
 * тож 201 на POST bookings (із секретним manage_url) і 404 від tenant.slug ішли з «no-cache, private». Тут
 * заголовок ставиться завжди, а пріоритет у bootstrap/app.php робить middleware найзовнішнім у маршруті: помилку,
 * кинуту глибше (tenant.slug, throttle, idempotent, контролер), Laravel рендерить у відповідь ще всередині
 * конвеєра маршруту, і вона теж проходить крізь цей middleware.
 */
final class PreventCaching
{
    public const string VALUE = 'no-store, private';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', self::VALUE);

        return $response;
    }
}
