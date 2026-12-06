<?php

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Csp\ContentSecurityPolicy;
use Closure;
use Illuminate\Foundation\Vite;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Content-Security-Policy на HTML-сторінках групи public (арх. 11.2; задача 1.3.4): політика й хеші inline-коду
 * поточного запиту — ContentSecurityPolicy. Лише на успішні відповіді й переадресації (< 400): стандартні сторінки
 * помилок Laravel мають власний inline-стиль і нічого з запиту не показують.
 *
 * З dev-сервером Vite (--profile frontend, файл public/hot) політику не ставимо: скрипти й HMR ідуть з іншого origin.
 */
final class AddContentSecurityPolicy
{
    public function __construct(
        private readonly ContentSecurityPolicy $policy,
        private readonly Vite $vite,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->policy->reset();
        $response = $next($request);

        if ($response->getStatusCode() < 400
            && str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            && ! $this->vite->isRunningHot()) {
            $response->headers->set('Content-Security-Policy', $this->policy->header());
        }

        return $response;
    }
}
