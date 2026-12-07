<?php

namespace App\Modules\Tenants\Jobs;

use App\Modules\Tenants\Actions\CompleteLandingImage;
use App\Modules\Tenants\Enums\LandingPhoto;
use App\Modules\Tenants\Support\LandingMedia;
use App\Platform\Media\ImageProcessor;
use App\Platform\Media\UnreadableImage;
use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Обробка фото лендінгу чи портфоліо в черзі media (Horizon, supervisor low, арх. 9.4, 11.7): з оригіналу —
 * варіанти WebP 320/640/1080/1600 без EXIF і GPS, для обкладинки — ще OG 1200×630 (Platform\Media\ImageProcessor).
 *
 * Обробка триває секунди, тож транзакція тенанта лише на запис результату (#[ManualTenantTransactions]):
 * CompleteLandingImage позначає фото ready чи failed і каже, чи воно ще потрібне; ні — файли прибираються.
 * Файл, який не прочитався, — failed без повторів; інша помилка — повтор (3 спроби), після останньої — failed.
 */
#[ManualTenantTransactions]
final class ProcessLandingImage implements ShouldQueue, TenantJob
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public function __construct(
        public readonly string $tenant,
        public readonly string $imageId,
        /** null — фото портфоліо. */
        public readonly ?LandingPhoto $photo,
    ) {
        $this->onQueue('media');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(LandingMedia $media, ImageProcessor $processor, TenantDb $tenantDb, CompleteLandingImage $complete): void
    {
        $original = $media->original($this->imageId);
        $processed = null;

        if ($original !== null) {
            try {
                $processed = $processor->process($original, withOg: $this->photo?->withOg() ?? false);
            } catch (UnreadableImage) {
                $processed = null;
            }
        }

        if ($processed !== null) {
            $media->storeVariants($this->imageId, $processed);
        }

        $used = $tenantDb->run($this->tenant, fn (Connection $db): bool => $complete->handle($db, $this->tenant, $this->imageId, $processed));

        if (! $used) {
            $media->delete($this->imageId, $processed?->widths() ?? []);
        }
    }

    /**
     * Після останньої спроби фото позначається failed, щоб застосунок не чекав його вічно.
     */
    public function failed(?Throwable $exception): void
    {
        $container = Container::getInstance();
        $complete = $container->make(CompleteLandingImage::class);

        $container->make(TenantDb::class)->run($this->tenant, fn (Connection $db): bool => $complete->handle($db, $this->tenant, $this->imageId, null));
    }
}
