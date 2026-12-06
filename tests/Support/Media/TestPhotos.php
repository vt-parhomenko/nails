<?php

namespace Tests\Support\Media;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Фото для тестів лендінгу й портфоліо (задача 1.3.1): JPEG, PNG і WebP, намальовані GD, і JPEG з EXIF — орієнтацією
 * й GPS-координатами (сегмент APP1 збирається вручну: GD метаданих не пише), щоб перевірити, що варіанти їх не мають.
 */
final class TestPhotos
{
    /** Координати в EXIF тестового фото: 50°27′ пн. ш., 30°31′ сх. д. (Київ). */
    public const array GPS = ['lat' => [50, 27, 0], 'lng' => [30, 31, 0]];

    public static function jpeg(int $width, int $height, ?int $orientation = null, bool $gps = false): string
    {
        $jpeg = self::draw($width, $height, static fn ($image) => imagejpeg($image, null, 90));

        if ($orientation === null && ! $gps) {
            return $jpeg;
        }

        $tiff = self::tiff($orientation ?? 1, $gps);
        $app1 = "\xFF\xE1".pack('n', 2 + 6 + strlen($tiff))."Exif\0\0".$tiff;

        // APP1 одразу після SOI (FF D8).
        return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
    }

    public static function png(int $width, int $height): string
    {
        return self::draw($width, $height, static fn ($image) => imagepng($image));
    }

    /**
     * Завантажений файл із справжнім вмістом: тип визначається за вмістом (finfo), як у справжньому запиті, а не за
     * розширенням імені, як у UploadedFile::fake().
     */
    public static function upload(string $contents, string $name = 'photo.jpg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');

        if ($path === false || file_put_contents($path, $contents) === false) {
            throw new RuntimeException('Cannot create a temporary upload.');
        }

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * EXIF із файлу, як його бачить ext-exif: false — EXIF немає.
     *
     * @return array<string, mixed>|false
     */
    public static function exif(string $contents): array|false
    {
        $path = tempnam(sys_get_temp_dir(), 'exif');

        if ($path === false) {
            throw new RuntimeException('Cannot create a temporary file.');
        }

        try {
            file_put_contents($path, $contents);

            return @exif_read_data($path) ?: false;
        } finally {
            @unlink($path);
        }
    }

    /**
     * Чи є у файлі будь-які сліди EXIF: сегмент APP1 «Exif» (JPEG), чанк EXIF чи XMP (WebP) або сирі байти координат.
     */
    public static function hasMetadata(string $contents): bool
    {
        return str_contains($contents, "Exif\0\0")
            || str_contains($contents, 'EXIF')
            || str_contains($contents, 'XMP ')
            || str_contains($contents, self::rationals(self::GPS['lat']));
    }

    /**
     * @param  callable(\GdImage): bool  $encode
     */
    private static function draw(int $width, int $height, callable $encode): string
    {
        $image = imagecreatetruecolor($width, $height) ?: throw new RuntimeException('GD cannot create an image.');
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 200, 60, 120));
        imagefilledrectangle($image, intdiv($width, 2), 0, $width, $height, (int) imagecolorallocate($image, 60, 120, 200));

        ob_start();
        $encode($image);

        return (string) ob_get_clean();
    }

    /**
     * Мінімальний TIFF (little endian): IFD0 з Orientation і посиланням на GPS IFD (широта, довгота з напрямками).
     */
    private static function tiff(int $orientation, bool $gps): string
    {
        $entry = static fn (int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count).str_pad($value, 4, "\0");
        $ifd0Count = $gps ? 2 : 1;
        $gpsOffset = 8 + 2 + $ifd0Count * 12 + 4;

        $ifd0 = pack('v', $ifd0Count).$entry(0x0112, 3, 1, pack('v', $orientation));

        if ($gps) {
            $ifd0 .= $entry(0x8825, 4, 1, pack('V', $gpsOffset));
        }

        $ifd0 .= pack('V', 0);

        if (! $gps) {
            return "II\x2A\x00".pack('V', 8).$ifd0;
        }

        $dataOffset = $gpsOffset + 2 + 4 * 12 + 4;
        $gpsIfd = pack('v', 4)
            .$entry(0x0001, 2, 2, "N\0")
            .$entry(0x0002, 5, 3, pack('V', $dataOffset))
            .$entry(0x0003, 2, 2, "E\0")
            .$entry(0x0004, 5, 3, pack('V', $dataOffset + 24))
            .pack('V', 0);

        return "II\x2A\x00".pack('V', 8).$ifd0.$gpsIfd.self::rationals(self::GPS['lat']).self::rationals(self::GPS['lng']);
    }

    /**
     * @param  list<int>  $degrees  градуси, хвилини, секунди
     */
    private static function rationals(array $degrees): string
    {
        return implode('', array_map(static fn (int $value): string => pack('VV', $value, 1), $degrees));
    }
}
