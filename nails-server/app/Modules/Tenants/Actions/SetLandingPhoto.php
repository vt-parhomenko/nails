<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Data\LandingImage;
use App\Modules\Tenants\Enums\LandingPhoto;
use App\Modules\Tenants\Jobs\ProcessLandingImage;
use App\Modules\Tenants\Support\LandingMedia;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Нове фото обкладинки чи аватара в чернетці лендінгу (POST /tenant/landing/photos/{photo}, арх. 11.7) або його
 * прибирання (remove()). Оригінал іде на диск media-originals, фото в чернетці — у стані processing; варіанти робить
 * задача ProcessLandingImage у черзі media після коміту. Попереднє фото цього місця, якого немає в опублікованій
 * версії, видаляється після коміту. Під блокуванням рядка tenant_landing; version++ і action_log (landing.photo_set,
 * landing.photo_remove).
 */
final readonly class SetLandingPhoto
{
    public function __construct(
        private LandingMedia $media,
        private Dispatcher $bus,
    ) {}

    public function handle(Connection $db, string $tenantId, LandingPhoto $photo, string $contents, ActorKind $actor, ?string $actorId, ?string $userId = null): LandingImage
    {
        $image = new LandingImage(LandingMedia::newImageId());
        $this->media->storeOriginal($image->imageId, $contents);

        try {
            $this->replace($db, $tenantId, $photo, $image, $actor, $actorId, $userId);
        } catch (Throwable $e) {
            $this->media->delete($image->imageId);

            throw $e;
        }

        $this->bus->dispatch((new ProcessLandingImage($tenantId, $image->imageId, $photo))->afterCommit());

        return $image;
    }

    public function remove(Connection $db, string $tenantId, LandingPhoto $photo, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        $this->replace($db, $tenantId, $photo, null, $actor, $actorId, $userId);
    }

    private function replace(Connection $db, string $tenantId, LandingPhoto $photo, ?LandingImage $image, ActorKind $actor, ?string $actorId, ?string $userId): void
    {
        $row = LandingRows::lock($db, $tenantId);
        $draft = LandingRows::draft($row);
        $old = $draft->photo($photo);

        if ($old === null && $image === null) {
            return;
        }

        $db->table('tenant_landing')->where('tenant_id', $tenantId)->update([
            'draft' => LandingRows::encode($draft->withPhoto($photo, $image)),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'landing',
            entityId: $tenantId,
            operation: $image === null ? 'landing.photo_remove' : 'landing.photo_set',
            before: [$photo->value => $old?->imageId],
            after: [$photo->value => $image?->imageId],
            versionAfter: (int) $row->version + 1,
            userId: $userId,
        );

        $published = LandingRows::published($row);

        if ($old !== null && ! in_array($old->imageId, $published?->imageIds() ?? [], true)) {
            $db->afterCommit(fn () => $this->media->delete($old->imageId, $old->widths));
        }
    }
}
