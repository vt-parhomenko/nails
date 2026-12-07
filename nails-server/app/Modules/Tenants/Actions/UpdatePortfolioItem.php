<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Data\PortfolioItemChanges;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Exceptions\PortfolioItemNotFound;
use App\Modules\Tenants\Support\LandingRows;
use App\Modules\Tenants\Support\PortfolioReferences;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use App\Platform\Support\VersionConflict;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Зміна фото портфоліо (PATCH /portfolio/{id}, арх. 7.4): підпис, майстер, послуга. Рядок FOR UPDATE, версія — з
 * If-Match (VersionConflict → 412). Нічого не змінилося — нічого не пишеться; інакше version++, action_log
 * portfolio.update (без тексту підпису) і, якщо фото вже на лендінгу, LandingChanged (purge).
 */
final readonly class UpdatePortfolioItem
{
    public function __construct(
        private PortfolioReferences $references,
        private TenantDirectory $tenants,
        private Dispatcher $events,
    ) {}

    /**
     * @throws PortfolioItemNotFound
     * @throws VersionConflict
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, string $itemId, int $expectedVersion, PortfolioItemChanges $changes, ActorKind $actor, ?string $actorId, ?string $userId = null): PortfolioItem
    {
        $fields = $changes->fields;
        $this->references->assert($fields['staff_id'] ?? null, $fields['service_id'] ?? null);
        LandingRows::lock($db, $tenantId);

        $row = $db->table('portfolio_items')->where('id', $itemId)->lockForUpdate()->first() ?? throw new PortfolioItemNotFound;

        if ((int) $row->version !== $expectedVersion) {
            throw new VersionConflict('portfolio_item', $expectedVersion, (int) $row->version);
        }

        $changed = array_keys(array_filter($fields, static fn (mixed $value, string $key): bool => $value !== $row->{$key}, ARRAY_FILTER_USE_BOTH));

        if ($changed !== []) {
            $db->table('portfolio_items')->where('id', $itemId)->update([
                ...array_intersect_key($fields, array_flip($changed)),
                'version' => $db->raw('version + 1'),
                'updated_at' => $db->raw('now()'),
            ]);

            $log = static fn (object|array $values): array => array_map(
                static fn (string $key): mixed => $key === 'caption' ? ((array) $values)[$key] !== null : ((array) $values)[$key],
                array_combine($changed, $changed),
            );

            ActionLog::record(
                $db,
                $tenantId,
                $actor,
                $actorId,
                entityType: 'portfolio_item',
                entityId: $itemId,
                operation: 'portfolio.update',
                before: $log($row),
                after: $log($fields),
                versionAfter: $expectedVersion + 1,
                userId: $userId,
            );

            if (PortfolioItem::fromRow($row)->isReady()) {
                $this->events->dispatch(new LandingChanged($tenantId, $this->slug($tenantId)));
            }
        }

        return PortfolioItem::fromRow($db->table('portfolio_items')->where('id', $itemId)->first() ?? throw new PortfolioItemNotFound);
    }

    private function slug(string $tenantId): string
    {
        return $this->tenants->profile($tenantId)->slug ?? throw new LogicException('The tenant is not visible.');
    }
}
