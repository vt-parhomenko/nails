<?php

namespace App\Modules\Ops\Support;

/**
 * Тексти згоди й політики в репозиторії: resources/legal/{locale}/{kind}/{version}.md (арх. 15.2).
 *
 * Один файл — одна версія: опублікований текст незмінний, тож змінений текст зберігається новим файлом
 * з новою версією. Версії порівнюються як рядки, тому їх називають датою публікації (2026-12-06).
 */
final class LegalTexts
{
    public static function path(string $kind, string $locale, string $version): string
    {
        return resource_path("legal/{$locale}/{$kind}/{$version}.md");
    }

    /**
     * Найновіша версія з наявних файлів або null.
     */
    public static function latestVersion(string $kind, string $locale): ?string
    {
        $files = glob(resource_path("legal/{$locale}/{$kind}/*.md")) ?: [];
        $versions = array_map(static fn (string $file): string => basename($file, '.md'), $files);
        sort($versions, SORT_STRING);

        return $versions === [] ? null : end($versions);
    }
}
