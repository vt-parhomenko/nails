<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\ImageStatus;

/**
 * Фото лендінгу (обкладинка, аватар) у JSON tenant_landing (арх. 4.2, 11.7): випадковий токен image_id (з нього —
 * адреси варіантів /media/l/{image_id}-{w}.webp і OG /media/l/{image_id}-og.jpg), стан обробки, розміри після
 * повороту й ширини готових варіантів. Відхилення від арх. 4.2: замість hero_photo_path/avatar_path — опис фото,
 * бо варіантів кілька.
 */
final readonly class LandingImage
{
    /**
     * @param  list<int>  $widths
     */
    public function __construct(
        public string $imageId,
        public ImageStatus $status = ImageStatus::Processing,
        public ?int $width = null,
        public ?int $height = null,
        public array $widths = [],
        public bool $hasOg = false,
    ) {}

    public function isReady(): bool
    {
        return $this->status === ImageStatus::Ready && $this->widths !== [];
    }

    /**
     * З JSON; невідома чи пошкоджена форма — null (фото немає).
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_string($value['image_id'] ?? null) || preg_match('/^[A-Za-z0-9]{24}$/D', $value['image_id']) !== 1) {
            return null;
        }

        $widths = is_array($value['widths'] ?? null)
            ? array_values(array_filter($value['widths'], static fn (mixed $w): bool => is_int($w) && $w > 0))
            : [];

        return new self(
            imageId: $value['image_id'],
            status: ImageStatus::tryFrom(is_string($value['status'] ?? null) ? $value['status'] : '') ?? ImageStatus::Processing,
            width: is_int($value['width'] ?? null) ? $value['width'] : null,
            height: is_int($value['height'] ?? null) ? $value['height'] : null,
            widths: $widths,
            hasOg: ($value['og'] ?? false) === true,
        );
    }

    /**
     * @return array{image_id: string, status: string, width: int|null, height: int|null, widths: list<int>, og: bool}
     */
    public function toArray(): array
    {
        return [
            'image_id' => $this->imageId,
            'status' => $this->status->value,
            'width' => $this->width,
            'height' => $this->height,
            'widths' => $this->widths,
            'og' => $this->hasOg,
        ];
    }
}
