<?php

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * tenant.slug — публічні сторінки й публічний API (/{slug}, /api/public/v1/{slug}/…, арх. 5.5):
 * тенант за параметром маршруту {slug} через tenant_id_by_slug(), транзакція на запит.
 *
 * Стоїть перед auth:sanctum (пріоритет — bootstrap/app.php): у Mini App токен належить ChannelIdentity,
 * яка лежить під RLS, тож тенант і транзакція мають з'явитися раніше за автентифікацію.
 */
final class TenantFromSlug
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDb $tenantDb,
        private readonly TenantSlugResolver $slugs,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $slug = $request->route('slug');

        $tenantId = is_string($slug) && $slug !== '' ? $this->slugs->tenantIdForSlug($slug) : null;

        if ($tenantId === null || ! TenantContext::isValidId($tenantId)) {
            throw new NotFoundHttpException;
        }

        return $this->context->scope($tenantId, fn (): Response => $this->tenantDb->wrapRequest($tenantId, $request, $next));
    }
}
