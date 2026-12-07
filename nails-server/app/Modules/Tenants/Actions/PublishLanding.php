<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\LandingContent;
use App\Modules\Tenants\Events\LandingPublished;
use App\Modules\Tenants\Support\LandingMedia;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Публікація лендінгу (POST /tenant/landing/publish, арх. 11.3, 11.7): чернетка стає опублікованою версією, яку
 * показує /{slug}. published_at = now(), cache_rev++, action_log landing.publish і подія LandingPublished (purge
 * сторінок тенанта й /sitemap.xml). Фото попередньої версії, яких немає ні в новій, ні в чернетці, видаляються після
 * коміту.
 */
final readonly class PublishLanding
{
    public function __construct(
        private TenantDirectory $tenants,
        private Dispatcher $events,
        private LandingMedia $media,
    ) {}

    public function handle(Connection $db, string $tenantId, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $slug = $this->tenants->profile($tenantId)->slug ?? throw new LogicException('The tenant is not visible.');
        $row = LandingRows::lock($db, $tenantId);
        $draft = LandingRows::draft($row);
        $previous = LandingRows::published($row);

        $db->table('tenant_landing')->where('tenant_id', $tenantId)->update([
            'published' => LandingRows::encode($draft),
            'published_at' => $db->raw('now()'),
            'cache_rev' => $db->raw('cache_rev + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'landing',
            entityId: $tenantId,
            operation: 'landing.publish',
            after: ['cache_rev' => (int) $row->cache_rev + 1, 'draft_version' => (int) $row->version],
            userId: $userId,
        );

        $this->events->dispatch(new LandingPublished($tenantId, $slug));
        $this->releaseUnused($db, $previous, $draft);
    }

    /**
     * Фото попередньої опублікованої версії, яких більше ніхто не показує, — видалити після коміту.
     */
    private function releaseUnused(Connection $db, ?LandingContent $previous, LandingContent $current): void
    {
        $unused = array_diff($previous?->imageIds() ?? [], $current->imageIds());

        if ($unused !== []) {
            $db->afterCommit(function () use ($unused): void {
                foreach ($unused as $imageId) {
                    $this->media->delete($imageId);
                }
            });
        }
    }
}
