<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Data\LandingContent;
use App\Modules\Tenants\Data\LandingImage;
use App\Modules\Tenants\Enums\ImageStatus;
use App\Modules\Tenants\Enums\LandingPhoto;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Media\ProcessedImage;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Результат обробки фото задачею ProcessLandingImage (арх. 11.7): фото портфоліо чи обкладинка/аватар у чернетці й
 * опублікованій версії лендінгу стають ready (розміри, ширини варіантів) або failed (файл не прочитався, $image = null).
 * Під блокуванням рядка tenant_landing; версії рядків не змінюються (обробка — не правка майстра, If-Match застосунку
 * не застаріває). Якщо фото вже видно на лендінгу (портфоліо, опублікована обкладинка чи аватар) — LandingChanged.
 *
 * Повертає, чи на фото ще хтось посилається: ні (фото видалили чи замінили під час обробки) — задача прибирає файли.
 */
final readonly class CompleteLandingImage
{
    public function __construct(
        private TenantDirectory $tenants,
        private Dispatcher $events,
    ) {}

    public function handle(Connection $db, string $tenantId, string $imageId, ?ProcessedImage $image): bool
    {
        $row = LandingRows::lock($db, $tenantId);
        $status = $image === null ? ImageStatus::Failed : ImageStatus::Ready;
        $visible = false;

        $updated = $db->table('portfolio_items')->where('image_id', $imageId)->update([
            'status' => $status->value,
            'width' => $image?->width,
            'height' => $image?->height,
            'variants' => json_encode($image?->widths() ?? [], JSON_THROW_ON_ERROR),
            'updated_at' => $db->raw('now()'),
        ]);
        $visible = $updated > 0 && $image !== null;

        $draft = self::complete(LandingRows::draft($row), $imageId, $status, $image);
        $published = self::complete(LandingRows::published($row), $imageId, $status, $image);

        if ($draft !== null || $published !== null) {
            $db->table('tenant_landing')->where('tenant_id', $tenantId)->update(array_filter([
                'draft' => $draft === null ? null : LandingRows::encode($draft),
                'published' => $published === null ? null : LandingRows::encode($published),
                'updated_at' => $db->raw('now()'),
            ], static fn (mixed $value): bool => $value !== null));
            $visible = $visible || ($published !== null && $image !== null);
        }

        if ($visible) {
            $slug = $this->tenants->profile($tenantId)->slug ?? throw new LogicException('The tenant is not visible.');
            $this->events->dispatch(new LandingChanged($tenantId, $slug));
        }

        return $updated > 0 || $draft !== null || $published !== null;
    }

    /**
     * Вміст із готовим (чи невдалим) фото $imageId; null — вміст на нього не посилається.
     */
    private static function complete(?LandingContent $content, string $imageId, ImageStatus $status, ?ProcessedImage $image): ?LandingContent
    {
        if ($content === null) {
            return null;
        }

        $result = null;

        foreach (LandingPhoto::cases() as $photo) {
            if (($result ?? $content)->photo($photo)?->imageId === $imageId) {
                $result = ($result ?? $content)->withPhoto($photo, new LandingImage(
                    imageId: $imageId,
                    status: $status,
                    width: $image?->width,
                    height: $image?->height,
                    widths: $image?->widths() ?? [],
                    hasOg: $image?->og !== null,
                ));
            }
        }

        return $result;
    }
}
