<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\PortfolioItem;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Exceptions\PortfolioItemNotFound;
use App\Modules\Tenants\Support\LandingMedia;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Видалення фото портфоліо (DELETE /portfolio/{id}, арх. 7.4): рядок, після коміту — оригінал і варіанти; action_log
 * portfolio.delete; LandingChanged (purge), якщо фото було на лендінгу. Позиції інших фото не змінюються.
 */
final readonly class DeletePortfolioItem
{
    public function __construct(
        private TenantDirectory $tenants,
        private LandingMedia $media,
        private Dispatcher $events,
    ) {}

    /**
     * @throws PortfolioItemNotFound
     */
    public function handle(Connection $db, string $tenantId, string $itemId, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        LandingRows::lock($db, $tenantId);
        $row = $db->table('portfolio_items')->where('id', $itemId)->lockForUpdate()->first() ?? throw new PortfolioItemNotFound;
        $item = PortfolioItem::fromRow($row);

        $db->table('portfolio_items')->where('id', $itemId)->delete();

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'portfolio_item',
            entityId: $itemId,
            operation: 'portfolio.delete',
            before: ['image_id' => $item->imageId, 'position' => $item->position],
            userId: $userId,
        );

        $db->afterCommit(fn () => $this->media->delete($item->imageId, $item->widths));

        if ($item->isReady()) {
            $this->events->dispatch(new LandingChanged($tenantId, $this->tenants->profile($tenantId)->slug ?? throw new LogicException('The tenant is not visible.')));
        }
    }
}
