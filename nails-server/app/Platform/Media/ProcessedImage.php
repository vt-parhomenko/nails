<?php

namespace App\Platform\Media;

/**
 * Результат обробки фото (ImageProcessor): розміри після повороту за EXIF, варіанти WebP за шириною й OG-зображення
 * 1200×630 (JPEG), якщо його просили. Жодних метаданих оригіналу (EXIF, GPS) у них немає: GD їх не записує.
 */
final readonly class ProcessedImage
{
    /**
     * @param  array<int, string>  $variants  ширина → WebP, за зростанням ширини
     */
    public function __construct(
        public int $width,
        public int $height,
        public array $variants,
        public ?string $og = null,
    ) {}

    /**
     * @return list<int>
     */
    public function widths(): array
    {
        return array_keys($this->variants);
    }
}
