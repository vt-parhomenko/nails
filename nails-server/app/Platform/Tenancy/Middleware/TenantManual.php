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
 * tenant.manual — довгі маршрути (завантаження аудіо, підключення бота, арх. 5.5): тенант із токена,
 * як у tenant.token, але без транзакції на весь запит. Контроллер працює з БД короткими блоками
 * TenantDb::run(), а зовнішні API викликає між ними, не тримаючи транзакцію й блокування.
 */
final class TenantManual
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

        return $this->context->scope($tenantId, function () use ($request, $next, $user, $tenantId): Response {
            $membershipId = $this->tenantDb->run($tenantId, fn (): ?string => $this->memberships->activeMembershipId($tenantId, $user))
                ?? throw new AccessDeniedHttpException('No active membership in this tenant.');

            $this->context->set($tenantId, Actor::membership($membershipId));

            return $next($request);
        });
    }
}
