<?php

namespace App\Modules\Ai\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Доступ до /internal/ai-eval/* (арх. 8.10; задача 1.5.7): маршрути реєструються лише в середовищі eval
 * (bootstrap/app.php), а тут ще раз — інакше 404, і лише із заголовком X-Eval-Token, рівним AI_EVAL_TOKEN (без
 * токена в оточенні — 404: ендпоінт вимкнено).
 */
final class EvalAccess
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('ai.evals.token');

        abort_unless(app()->environment('eval') && is_string($token) && $token !== '', 404);
        abort_unless(hash_equals($token, (string) $request->header('X-Eval-Token')), 401);

        return $next($request);
    }
}
