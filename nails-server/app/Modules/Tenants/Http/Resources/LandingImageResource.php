<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Support\LandingMedia;

/**
 * Опис фото для API майстра (арх. 7.4): стан обробки, розміри й адреси готових варіантів.
 */
final class LandingImageResource
{
    /**
     * @param  list<int>  $widths
     * @return array{status: string, width: int|null, height: int|null, url: string|null, thumbnail_url: string|null}
     */
    public static function toArray(string $imageId, string $status, ?int $width, ?int $height, array $widths): array
    {
        return [
            /** `processing` — варіанти ще робляться (оновіть за кілька секунд), `ready`, `failed` — файл не прочитався. */
            'status' => $status,
            'width' => $width,
            'height' => $height,
            /** Варіант до 1080 пікселів завширшки; `null`, доки фото не готове. */
            'url' => LandingMedia::src($imageId, $widths, 1080),
            /** Варіант 320 пікселів для списків; `null`, доки фото не готове. */
            'thumbnail_url' => LandingMedia::src($imageId, $widths, 320),
        ];
    }
}
