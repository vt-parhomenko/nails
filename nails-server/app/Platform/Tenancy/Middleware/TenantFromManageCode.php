<?php

namespace App\Platform\Tenancy\Middleware;

use App\Platform\Tenancy\Contracts\ManageCodeResolver;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * tenant.manage_code — сторінка й API керування записом за посиланням (/b/{code}, /api/public/v1/b/{code}/…; арх. 5.5,
 * 11.5; задача 1.3.3): тенант і запис за параметром маршруту {code} через appointment_by_manage_code(), транзакція
 * тенанта на запит (як tenant.slug: коміт при статусі < 400). Невідомий чи прострочений код — 404.
 *
 * Стоїть після throttle (пріоритет — bootstrap/app.php): ліміт 30/хв з IP рахує кожну спробу, зокрема з невідомим
 * кодом, тож перебір кодів упирається в ліміт раніше, ніж доходить до БД.
 */
final class TenantFromManageCode
{
    /** Атрибут запиту з id запису, знайденого за кодом. */
    public const string APPOINTMENT_ATTRIBUTE = 'manage_code.appointment_id';

    public function __construct(
        private readonly TenantContext $context,
        private readonly TenantDb $tenantDb,
        private readonly ManageCodeResolver $codes,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $code = $request->route('code');
        $resolved = is_string($code) && $code !== '' ? $this->codes->resolve($code) : null;

        if ($resolved === null || ! TenantContext::isValidId($resolved->tenantId)) {
            throw new NotFoundHttpException;
        }

        $request->attributes->set(self::APPOINTMENT_ATTRIBUTE, $resolved->appointmentId);
        $tenantId = $resolved->tenantId;

        return $this->context->scope($tenantId, fn (): Response => $this->tenantDb->wrapRequest($tenantId, $request, $next));
    }

    /** id запису, знайденого middleware за кодом; без middleware на маршруті — помилка розробника. */
    public static function appointmentId(Request $request): string
    {
        $id = $request->attributes->get(self::APPOINTMENT_ATTRIBUTE);

        return is_string($id) ? $id : throw new LogicException('The route has no tenant.manage_code middleware.');
    }
}
