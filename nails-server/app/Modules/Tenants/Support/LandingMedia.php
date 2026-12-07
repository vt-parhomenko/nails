<?php

namespace App\Modules\Tenants\Support;

use App\Platform\Media\ImageProcessor;
use App\Platform\Media\ProcessedImage;
use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;

/**
 * Файли фото лендінгу й портфоліо (арх. 11.7, 14.2): оригінал — диск media-originals (storage/app/private, назовні не
 * віддається: у ньому EXIF і GPS), варіанти — диск media (storage/app/public/media, Caddy віддає /media/* з
 * immutable-кешем). Імена — випадковий токен фото (image_id, 24 символи base62): не розкривають ні тенанта, ні час
 * (арх. 4.0), а новий файл — завжди нове ім'я, тож кеш назавжди безпечний.
 *
 * Без стану: диски беруться з менеджера на кожен виклик.
 */
final readonly class LandingMedia
{
    public const string PUBLIC_DISK = 'media';

    public const string ORIGINALS_DISK = 'media-originals';

    public function __construct(private Filesystems $filesystems) {}

    public static function newImageId(): string
    {
        return Str::random(24);
    }

    public static function variantPath(string $imageId, int $width): string
    {
        return "l/{$imageId}-{$width}.webp";
    }

    public static function ogPath(string $imageId): string
    {
        return "l/{$imageId}-og.jpg";
    }

    /** Публічна адреса файлу з диска media (PUBLIC_BASE_URL/media/…). */
    public static function url(string $path): string
    {
        return rtrim((string) config('app.public_url'), '/').'/media/'.$path;
    }

    /**
     * Варіант, найближчий до потрібної ширини згори (або найширший).
     *
     * @param  list<int>  $widths
     */
    public static function src(string $imageId, array $widths, int $preferred): ?string
    {
        if ($widths === []) {
            return null;
        }

        sort($widths);
        $width = array_values(array_filter($widths, static fn (int $w): bool => $w >= $preferred))[0] ?? $widths[count($widths) - 1];

        return self::url(self::variantPath($imageId, $width));
    }

    /**
     * @param  list<int>  $widths
     */
    public static function srcset(string $imageId, array $widths): string
    {
        sort($widths);

        return implode(', ', array_map(static fn (int $w): string => self::url(self::variantPath($imageId, $w))." {$w}w", $widths));
    }

    public function storeOriginal(string $imageId, string $contents): void
    {
        $this->originals()->put($imageId, $contents);
    }

    public function original(string $imageId): ?string
    {
        $disk = $this->originals();

        return $disk->exists($imageId) ? $disk->get($imageId) : null;
    }

    public function storeVariants(string $imageId, ProcessedImage $image): void
    {
        $disk = $this->public();

        foreach ($image->variants as $width => $contents) {
            $disk->put(self::variantPath($imageId, $width), $contents);
        }

        if ($image->og !== null) {
            $disk->put(self::ogPath($imageId), $image->og);
        }
    }

    /**
     * Оригінал і всі можливі варіанти фото. Відсутні файли пропускаються.
     *
     * @param  list<int>  $widths  ширини, відомі з БД (крім стандартних)
     */
    public function delete(string $imageId, array $widths = []): void
    {
        $paths = array_map(static fn (int $w): string => self::variantPath($imageId, $w), array_unique([...ImageProcessor::WIDTHS, ...$widths]));
        $paths[] = self::ogPath($imageId);
        $public = $this->public();
        $public->delete(array_values(array_filter($paths, static fn (string $path): bool => $public->exists($path))));

        if ($this->originals()->exists($imageId)) {
            $this->originals()->delete($imageId);
        }
    }

    private function public(): Filesystem
    {
        return $this->filesystems->disk(self::PUBLIC_DISK);
    }

    private function originals(): Filesystem
    {
        return $this->filesystems->disk(self::ORIGINALS_DISK);
    }
}
