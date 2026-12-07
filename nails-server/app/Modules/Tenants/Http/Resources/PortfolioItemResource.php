<?php

namespace App\Modules\Tenants\Http\Resources;

use App\Modules\Tenants\Data\PortfolioItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Фото портфоліо (арх. 7.4, 11.7): GET /portfolio, POST /portfolio, PATCH /portfolio/{id}.
 *
 * @property-read PortfolioItem $resource
 */
final class PortfolioItemResource extends JsonResource
{
    public function __construct(private readonly PortfolioItem $item)
    {
        parent::__construct($item);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $image = LandingImageResource::toArray($this->item->imageId, $this->item->status->value, $this->item->width, $this->item->height, $this->item->widths);

        return [
            'id' => $this->item->id,
            /** `processing` — варіанти ще робляться, `ready` — фото на лендінгу, `failed` — файл не прочитався. */
            'status' => $image['status'],
            'width' => $image['width'],
            'height' => $image['height'],
            /** Варіант до 1080 пікселів завширшки; `null`, доки фото не готове. */
            'url' => $image['url'],
            /** Варіант 320 пікселів для списків; `null`, доки фото не готове. */
            'thumbnail_url' => $image['thumbnail_url'],
            'caption' => $this->item->caption,
            'staff_id' => $this->item->staffId,
            'service_id' => $this->item->serviceId,
            /** Позиція в портфоліо (0 — перше). */
            'position' => $this->item->position,
            /** Версія для заголовка `If-Match` у `PATCH /portfolio/{id}`. */
            'version' => $this->item->version,
        ];
    }
}
