<?php

namespace App\Modules\Ai\Support;

use Illuminate\Contracts\Filesystem\Factory as Filesystems;
use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * Файли аудіо голосових команд (voice_inputs.audio_path, арх. 8.3, 9.6): приватний диск ai.voice.disk (voice —
 * storage/app/private/voice, том media на сервері), назовні не віддається. Шлях — «тенант/рік-місяць/id.розширення»:
 * id голосового входу (UUIDv7) і так є в БД, а тенант у шляху дає змогу стерти все аудіо тенанта одним каталогом.
 *
 * Без стану: диск береться з менеджера на кожен виклик.
 */
final readonly class VoiceAudio
{
    public function __construct(private Filesystems $filesystems) {}

    /** Тип без параметрів («audio/mp4; codecs=mp4a» → «audio/mp4»), у нижньому регістрі. */
    public static function baseMime(string $mimeType): string
    {
        return strtolower(trim(explode(';', $mimeType)[0]));
    }

    public static function extension(string $mimeType): string
    {
        return match (self::baseMime($mimeType)) {
            'audio/mp4', 'audio/m4a', 'audio/x-m4a' => 'm4a',
            'audio/aac' => 'aac',
            'audio/mpeg' => 'mp3',
            'audio/ogg' => 'ogg',
            'audio/webm' => 'webm',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/flac' => 'flac',
            default => 'bin',
        };
    }

    public static function path(string $tenantId, string $voiceInputId, string $month, string $mimeType): string
    {
        return "{$tenantId}/{$month}/{$voiceInputId}.".self::extension($mimeType);
    }

    public function put(string $path, string $bytes): void
    {
        $this->disk()->put($path, $bytes);
    }

    public function get(string $path): ?string
    {
        $disk = $this->disk();

        return $disk->exists($path) ? $disk->get($path) : null;
    }

    public function delete(string $path): void
    {
        $this->disk()->delete($path);
    }

    private function disk(): Filesystem
    {
        return $this->filesystems->disk(config()->string('ai.voice.disk', 'voice'));
    }
}
