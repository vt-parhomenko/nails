<?php

namespace App\Modules\Tenants\Support;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;

/**
 * Тенант публічної сторінки за slug через SECURITY DEFINER-функцію tenant_id_by_slug() (арх. 5.3, 5.5; задача 1.1.6).
 *
 * Викликається middleware tenant.slug ще до транзакції тенанта, тому окремим запитом на з'єднанні pgsql без
 * контексту: функція бачить tenants в обхід RLS, але повертає лише id активного тенанта. Рядок, що не може
 * бути slug (TenantSlug), до БД не доходить. Старі slug (is_current = false) з'являться разом з
 * tenant_slug_history і 301 у задачі 1.3.1; поки знаходиться лише поточний slug.
 *
 * Без стану, тож звичайне (не scoped) зв'язування.
 */
final readonly class DatabaseTenantSlugResolver implements TenantSlugResolver
{
    public function __construct(private DatabaseManager $db) {}

    public function tenantIdForSlug(string $slug): ?string
    {
        if (! TenantSlug::isValid($slug)) {
            return null;
        }

        $row = $this->db->connection(TenantDb::CONNECTION)
            ->selectOne('select tenant_id from tenant_id_by_slug(?) where is_current', [$slug]);

        $tenantId = is_object($row) ? ($row->tenant_id ?? null) : null;

        return is_string($tenantId) ? $tenantId : null;
    }
}
