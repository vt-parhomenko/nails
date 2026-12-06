<?php

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Actor;
use App\Platform\Tenancy\Contracts\MembershipResolver;
use App\Platform\Tenancy\Middleware\Concerns\ResolvesTenantFromToken;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * tenant.token — API майстра (арх. 5.5): тенант із токена, перевірка активного членства,
 * уся відповідь в одній транзакції тенанта (коміт при статусі < 400).
 *
 * Стоїть після auth:sanctum і перед SubstituteBindings (пріоритет — bootstrap/app.php),
 * тож прив'язка моделей маршруту вже бачить контекст тенанта.
 */
final class TenantFromToken
{
    use ResolvesTenantFromToken;

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDb $tenantDb,
        private readonly MembershipResolver $memberships,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        [$user, $tenantId] = $this->tenantFromToken($request);

        return $this->context->scope($tenantId, fn (): Response => $this->tenantDb->wrapRequest(
            $tenantId,
            $request,
            function (Request $request) use ($next, $user, $tenantId): Response {
                $membershipId = $this->memberships->activeMembershipId($tenantId, $user)
                    ?? throw new AccessDeniedHttpException('No active membership in this tenant.');

                $this->context->set($tenantId, Actor::membership($membershipId));

                return $next($request);
            },
        ));
    }
}
