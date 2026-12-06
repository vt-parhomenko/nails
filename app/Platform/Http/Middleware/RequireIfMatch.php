<?php

namespace App\Platform\Http\Middleware;

use App\Platform\Http\Problems\IfMatchRequired;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * if.match — оптимістичне блокування змін (арх. 7.1): PATCH вимагає заголовок If-Match з версією ресурсу (поле
 * version його останньої відповіді).
 *
 * - Приймає «7», а також ETag-форми «"7"» і «W/"7"».
 * - Немає заголовка, «*», список версій чи не число — 428 precondition_required (IfMatchRequired).
 * - Саму версію з поточною порівнює Action під блокуванням рядка: розбіжність — 412 version_mismatch (VersionMismatch).
 *
 * Версію контролер бере через RequireIfMatch::version($request).
 */
final class RequireIfMatch
{
    public const string HEADER = 'If-Match';

    private const string ATTRIBUTE = 'if_match_version';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $value = $request->headers->get(self::HEADER);

        if (! is_string($value) || preg_match('/^\s*(?:W\/)?"?(\d{1,9})"?\s*$/D', $value, $matches) !== 1) {
            throw new IfMatchRequired;
        }

        $request->attributes->set(self::ATTRIBUTE, (int) $matches[1]);

        return $next($request);
    }

    /**
     * Версія з If-Match поточного запиту. Маршрут має мати middleware if.match.
     */
    public static function version(Request $request): int
    {
        $version = $request->attributes->get(self::ATTRIBUTE);

        return is_int($version) ? $version : throw new LogicException('The route has no if.match middleware.');
    }
}
