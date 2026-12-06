<?php

namespace App\Modules\Tenants\Support;

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\ResolvedSlug;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;

/**
 * Тенант публічної сторінки за slug через SECURITY DEFINER-функції tenant_id_by_slug() і tenant_current_slug()
 * (арх. 5.3, 5.5; задачі 1.1.6 і 1.3.1).
 *
 * Викликається middleware tenant.slug ще до транзакції тенанта, тому окремим запитом на з'єднанні pgsql без
 * контексту: функції бачать tenants і tenant_slug_history в обхід RLS, але повертають лише id і slug активного
 * тенанта. Рядок, що не може бути slug (TenantSlug), до БД не доходить. Старий slug (is_current = false) знаходить
 * того самого тенанта: сторінки віддають 301 на поточний, публічний API приймає його як синонім.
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

    public function resolve(string $slug): ?ResolvedSlug
    {
        if (! TenantSlug::isValid($slug)) {
            return null;
        }

        $row = $this->db->connection(TenantDb::CONNECTION)->selectOne(
            'select r.tenant_id, case when r.is_current then ? else tenant_current_slug(?) end as current_slug from tenant_id_by_slug(?) r',
            [$slug, $slug, $slug],
        );

        $tenantId = is_object($row) ? ($row->tenant_id ?? null) : null;
        $current = is_object($row) ? ($row->current_slug ?? null) : null;

        return is_string($tenantId) && is_string($current) ? new ResolvedSlug($tenantId, $current) : null;
    }
}
