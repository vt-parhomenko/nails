<?php

namespace App\Modules\Ai\Support;

/**
 * Тривалість аудіо з самого файлу, без ffmpeg (задача 1.5.3): MPEG-4 (M4A від MediaRecorder застосунку, арх. 8.3) —
 * з атома moov/mvhd (або mdhd першої доріжки, якщо в mvhd нуль), WAV — розмір даних / byte rate. Для інших форматів і
 * пошкоджених файлів — null: тоді тривалість бере викликач (з запиту чи оцінкою за розміром).
 *
 * Тривалість потрібна до виклику STT: оцінка вартості для CostMeter (секунди × ціна) і межа 60 с (арх. 8.3).
 */
final class AudioDuration
{
    /** Найбільша глибина вкладення атомів, яку обходимо (moov → trak → mdia → mdhd). */
    private const int MAX_DEPTH = 4;

    public static function milliseconds(string $bytes, string $mimeType): ?int
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0]));

        $ms = match (true) {
            in_array($mime, ['audio/mp4', 'audio/m4a', 'audio/x-m4a', 'video/mp4'], true) || self::looksLikeMp4($bytes) => self::mp4($bytes),
            in_array($mime, ['audio/wav', 'audio/x-wav', 'audio/wave'], true) || str_starts_with($bytes, 'RIFF') => self::wav($bytes),
            default => null,
        };

        return $ms !== null && $ms > 0 ? $ms : null;
    }

    private static function looksLikeMp4(string $bytes): bool
    {
        return strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp';
    }

    private static function mp4(string $bytes): ?int
    {
        $moov = self::box($bytes, 0, strlen($bytes), 'moov');

        if ($moov === null) {
            return null;
        }

        [$start, $end] = $moov;
        $mvhd = self::box($bytes, $start, $end, 'mvhd');
        $ms = $mvhd === null ? null : self::headerDuration($bytes, $mvhd[0], 'mvhd');

        if ($ms !== null && $ms > 0) {
            return $ms;
        }

        $mdhd = self::nested($bytes, $start, $end, ['trak', 'mdia', 'mdhd']);

        return $mdhd === null ? null : self::headerDuration($bytes, $mdhd[0], 'mdhd');
    }

    /**
     * Вміст атома mvhd/mdhd: version (1 байт), flags (3), часи створення й зміни (4 чи 8), timescale (4), duration (4 чи 8).
     */
    private static function headerDuration(string $bytes, int $offset, string $type): ?int
    {
        $version = ord($bytes[$offset] ?? "\xff");

        if ($version === 0) {
            $fields = @unpack('Ntimescale/Nduration', $bytes, $offset + 12);
        } elseif ($version === 1) {
            $fields = @unpack('Ntimescale/Jduration', $bytes, $offset + 20);
        } else {
            return null;
        }

        if (! is_array($fields) || ! is_int($fields['timescale'] ?? null) || $fields['timescale'] <= 0 || ! is_int($fields['duration'] ?? null)) {
            return null;
        }

        // 0xFFFFFFFF у mvhd версії 0 — «тривалість невідома».
        if ($fields['duration'] < 0 || ($version === 0 && $fields['duration'] === 0xFFFFFFFF)) {
            return null;
        }

        return intdiv($fields['duration'] * 1000 + intdiv($fields['timescale'], 2), $fields['timescale']);
    }

    /**
     * @param  list<string>  $path
     * @return array{int, int}|null
     */
    private static function nested(string $bytes, int $start, int $end, array $path): ?array
    {
        foreach (array_slice($path, 0, self::MAX_DEPTH) as $type) {
            $box = self::box($bytes, $start, $end, $type);

            if ($box === null) {
                return null;
            }

            [$start, $end] = $box;
        }

        return [$start, $end];
    }

    /**
     * Перший атом типу $type серед атомів [$start, $end): межі його вмісту (без заголовка).
     *
     * @return array{int, int}|null
     */
    private static function box(string $bytes, int $start, int $end, string $type): ?array
    {
        $offset = $start;

        while ($offset + 8 <= $end) {
            $header = unpack('Nsize/a4type', $bytes, $offset);

            if (! is_array($header)) {
                return null;
            }

            $size = (int) $header['size'];
            $headerLength = 8;

            if ($size === 1) {
                $large = @unpack('J', $bytes, $offset + 8);
                $size = is_array($large) ? (int) $large[1] : 0;
                $headerLength = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;
            }

            if ($size < $headerLength || $offset + $size > $end) {
                return null;
            }

            if ($header['type'] === $type) {
                return [$offset + $headerLength, $offset + $size];
            }

            $offset += $size;
        }

        return null;
    }

    private static function wav(string $bytes): ?int
    {
        if (strlen($bytes) < 12 || ! str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WAVE') {
            return null;
        }

        $offset = 12;
        $byteRate = null;

        while ($offset + 8 <= strlen($bytes)) {
            $chunk = unpack('a4id/Vsize', $bytes, $offset);

            if (! is_array($chunk)) {
                return null;
            }

            $size = (int) $chunk['size'];

            if ($chunk['id'] === 'fmt ') {
                $fmt = @unpack('vformat/vchannels/Vrate/VbyteRate', $bytes, $offset + 8);
                $byteRate = is_array($fmt) ? (int) $fmt['byteRate'] : null;
            } elseif ($chunk['id'] === 'data') {
                if ($byteRate === null || $byteRate <= 0) {
                    return null;
                }

                // Запис, що ще йде, пише розмір 0 чи 0xFFFFFFFF: беремо те, що є у файлі.
                $available = strlen($bytes) - $offset - 8;
                $size = $size === 0 || $size > $available ? $available : $size;

                return intdiv($size * 1000 + intdiv($byteRate, 2), $byteRate);
            }

            $offset += 8 + $size + ($size % 2);
        }

        return null;
    }
}
