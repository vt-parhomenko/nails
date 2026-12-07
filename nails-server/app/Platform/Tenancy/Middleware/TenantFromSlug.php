<?php

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * tenant.slug — публічні сторінки й публічний API (/{slug}, /api/public/v1/{slug}/…, арх. 5.5):
 * тенант за параметром маршруту {slug} через tenant_id_by_slug(), транзакція на запит.
 *
 * Старий slug (tenant_slug_history, задача 1.3.1): з параметром redirect (tenant.slug:redirect, HTML-сторінки) GET і
 * HEAD отримують 301 на ту саму адресу з поточним slug (у межах того самого хоста — вимога Mini App, арх. 11.8);
 * без нього (публічний API) старий slug працює як синонім — острівець зі сторінки, відкритої до зміни, не ламається.
 *
 * Стоїть перед auth:sanctum (пріоритет — bootstrap/app.php): у Mini App токен належить ChannelIdentity,
 * яка лежить під RLS, тож тенант і транзакція мають з'явитися раніше за автентифікацію.
 */
final class TenantFromSlug
{
    /** Параметр middleware для HTML-сторінок: старий slug — 301 на поточний. */
    public const string REDIRECT = 'redirect';

    /** Скільки браузер і edge тримають 301: slug можна повернути, тож не назавжди. */
    private const int REDIRECT_MAX_AGE = 3600;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDb $tenantDb,
        private readonly TenantSlugResolver $slugs,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $slug = $request->route('slug');
        $resolved = is_string($slug) && $slug !== '' ? $this->slugs->resolve($slug) : null;

        if ($resolved === null || ! TenantContext::isValidId($resolved->tenantId)) {
            throw new NotFoundHttpException;
        }

        if ($mode === self::REDIRECT && ! $resolved->isCurrent($slug) && $request->isMethodCacheable()) {
            return self::redirect($request, $slug, $resolved->currentSlug);
        }

        $tenantId = $resolved->tenantId;

        return $this->context->scope($tenantId, fn (): Response => $this->tenantDb->wrapRequest($tenantId, $request, $next));
    }

    private static function redirect(Request $request, string $oldSlug, string $currentSlug): RedirectResponse
    {
        $path = $request->getPathInfo();
        $rest = substr($path, strlen('/'.$oldSlug));
        $query = $request->getQueryString();
        $url = $request->getSchemeAndHttpHost().$request->getBaseUrl().'/'.$currentSlug.$rest.($query === null ? '' : '?'.$query);

        return new RedirectResponse($url, 301, ['Cache-Control' => 'public, max-age='.self::REDIRECT_MAX_AGE]);
    }
}
