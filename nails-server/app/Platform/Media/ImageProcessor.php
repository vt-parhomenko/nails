<?php

namespace App\Platform\Media;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\DecoderException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Варіанти завантаженого фото для публічних сторінок (арх. 11.7): WebP шириною 320, 640, 1080 і 1600 (не більше за
 * оригінал; вужчий за 1600 оригінал дає ще й варіант власної ширини) і OG-зображення 1200×630 (JPEG, обрізка по
 * центру) для обкладинки. Перед масштабуванням фото повертається за EXIF Orientation; метадані (EXIF, GPS, XMP,
 * ICC) у варіанти не потрапляють — енкодери GD їх не пишуть, тест це перевіряє.
 *
 * Лише в задачі черги media (Horizon, CLI з memory_limit 512M), не в HTTP-воркері FrankenPHP: декодування 36 Мп фото —
 * ~150 МБ пам'яті. Розміри обмежує валідація завантаження (MAX_SIDE) ще до декодування. Без стану.
 */
final class ImageProcessor
{
    /** Ширини варіантів WebP (арх. 11.7). */
    public const array WIDTHS = [320, 640, 1080, 1600];

    /** Найдовша сторона оригіналу, яку приймаємо (≈ 36 Мп за 6000×6000). */
    public const int MAX_SIDE = 6000;

    /** Найкоротша сторона оригіналу: менше — замало для сторінки. */
    public const int MIN_SIDE = 320;

    public const int OG_WIDTH = 1200;

    public const int OG_HEIGHT = 630;

    private const int WEBP_QUALITY = 80;

    private const int JPEG_QUALITY = 82;

    /**
     * @throws UnreadableImage
     */
    public function process(string $binary, bool $withOg = false): ProcessedImage
    {
        $manager = new ImageManager(new Driver, autoOrientation: true, decodeAnimation: false, strip: true);

        try {
            $image = $manager->decodeBinary($binary);
        } catch (DecoderException $e) {
            throw UnreadableImage::because($e);
        }

        // Найбільший варіант — 1600: далі все рахується з нього, а не з повного оригіналу.
        $image->scaleDown(width: max(self::WIDTHS));
        $width = $image->width();
        $height = $image->height();
        $variants = [];

        foreach (self::widths($width) as $target) {
            $variants[$target] = self::webp($target === $width ? $image : (clone $image)->scaleDown(width: $target));
        }

        $og = $withOg
            ? (clone $image)->cover(self::OG_WIDTH, self::OG_HEIGHT)->encode(new JpegEncoder(quality: self::JPEG_QUALITY, strip: true))->toString()
            : null;

        return new ProcessedImage($width, $height, $variants, $og);
    }

    /**
     * Ширини варіантів для фото шириною $width (після повороту й обмеження 1600): стандартні, не ширші за фото,
     * плюс сама ширина фото, якщо вона вужча за найбільшу стандартну.
     *
     * @return list<int>
     */
    public static function widths(int $width): array
    {
        $widths = array_values(array_filter(self::WIDTHS, static fn (int $w): bool => $w <= $width));

        if ($width < max(self::WIDTHS) && ! in_array($width, $widths, true)) {
            $widths[] = $width;
        }

        sort($widths);

        return $widths;
    }

    private static function webp(ImageInterface $image): string
    {
        return $image->encode(new WebpEncoder(quality: self::WEBP_QUALITY, strip: true))->toString();
    }
}
