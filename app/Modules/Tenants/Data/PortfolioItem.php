<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\ImageStatus;
use stdClass;

/**
 * Фото портфоліо (portfolio_items, арх. 4.2, 11.7): токен фото для адрес варіантів, стан обробки, розміри й ширини
 * варіантів, підпис, необов'язкові майстер і послуга, позиція й версія для If-Match.
 */
final readonly class PortfolioItem
{
    /**
     * @param  list<int>  $widths
     */
    public function __construct(
        public string $id,
        public string $imageId,
        public ImageStatus $status,
        public ?int $width,
        public ?int $height,
        public array $widths,
        public ?string $caption,
        public ?string $staffId,
        public ?string $serviceId,
        public int $position,
        public int $version,
    ) {}

    public static function fromRow(stdClass $row): self
    {
        $widths = json_decode(is_string($row->variants ?? null) ? $row->variants : '[]', true);

        return new self(
            id: (string) $row->id,
            imageId: (string) $row->image_id,
            status: ImageStatus::from((string) $row->status),
            width: $row->width === null ? null : (int) $row->width,
            height: $row->height === null ? null : (int) $row->height,
            widths: is_array($widths) ? array_values(array_filter($widths, is_int(...))) : [],
            caption: $row->caption === null ? null : (string) $row->caption,
            staffId: $row->staff_id === null ? null : (string) $row->staff_id,
            serviceId: $row->service_id === null ? null : (string) $row->service_id,
            position: (int) $row->position,
            version: (int) $row->version,
        );
    }

    public function isReady(): bool
    {
        return $this->status === ImageStatus::Ready && $this->widths !== [];
    }
}
