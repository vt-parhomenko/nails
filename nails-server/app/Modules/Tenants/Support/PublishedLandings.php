<?php

namespace App\Modules\Tenants\Support;

use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use stdClass;

/**
 * Опубліковані індексовані лендінги всіх тенантів для /sitemap.xml (арх. 11.3, 11.7) — через SECURITY DEFINER-функцію
 * published_tenant_slugs(), поза транзакцією тенанта (як пошук тенанта за slug): назовні йдуть лише slug і дата
 * публікації — те, що й так публічне. Без стану.
 */
final readonly class PublishedLandings
{
    public function __construct(private DatabaseManager $db) {}

    /**
     * @return list<array{url: string, published_at: CarbonImmutable}>
     */
    public function all(): array
    {
        $rows = $this->db->connection(TenantDb::CONNECTION)->select('select slug, published_at from published_tenant_slugs()');

        return array_values(array_map(static fn (stdClass $row): array => [
            'url' => TenantLinks::landing((string) $row->slug),
            'published_at' => CarbonImmutable::parse((string) $row->published_at),
        ], $rows));
    }
}
