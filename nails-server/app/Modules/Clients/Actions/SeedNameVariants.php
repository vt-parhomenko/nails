<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\NameVariantsSeedResult;
use App\Modules\Clients\Support\NameNormalizer;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Наповнення глобального довідника name_variants (names:seed, арх. 4.1, 8.5.5) з database/seeders/data/name_variants_uk.php.
 *
 * Канон і форми нормалізуються так само, як clients.search_name (NameNormalizer); форма, що збіглася з каноном,
 * пропускається. Набір рядків стає рівно таким, як у файлі: нові додаються, зайві видаляються (на довідник ніщо не
 * посилається). Повторний запуск нічого не змінює. Пише на з'єднанні викликача: names:seed — pgsql_ops (nails_app
 * довідник лише читає).
 */
final class SeedNameVariants
{
    /** Той самий формат, що й CHECK name_variants_normalized. */
    public const string NORMALIZED = '/^[а-яіїґ-]{2,30}$/u';

    /**
     * @param  array<string, list<string>>  $data  канон => форми
     */
    public function handle(Connection $db, array $data): NameVariantsSeedResult
    {
        $pairs = self::pairs($data);
        $existing = [];

        foreach ($db->table('name_variants')->get(['canonical', 'variant']) as $row) {
            $existing[$row->canonical."\0".$row->variant] = [(string) $row->canonical, (string) $row->variant];
        }

        $inserted = 0;

        foreach (array_chunk(array_values(array_diff_key($pairs, $existing)), 500) as $chunk) {
            $inserted += $db->table('name_variants')->insertOrIgnore(array_map(
                static fn (array $pair): array => ['canonical' => $pair[0], 'variant' => $pair[1]],
                $chunk,
            ));
        }

        $deleted = 0;

        foreach (array_diff_key($existing, $pairs) as [$canonical, $variant]) {
            $deleted += $db->table('name_variants')->where('canonical', $canonical)->where('variant', $variant)->delete();
        }

        return new NameVariantsSeedResult($inserted, $deleted, count($pairs));
    }

    /**
     * Пари (канон, форма) у нормалізованому вигляді за ключем «канон\0форма».
     *
     * @param  array<string, list<string>>  $data
     * @return array<string, array{string, string}>
     */
    public static function pairs(array $data): array
    {
        $pairs = [];

        foreach ($data as $canonical => $variants) {
            $canon = self::normalized((string) $canonical);

            foreach ($variants as $variant) {
                $form = self::normalized($variant);

                if ($form !== $canon) {
                    $pairs[$canon."\0".$form] = [$canon, $form];
                }
            }
        }

        ksort($pairs);

        return $pairs;
    }

    private static function normalized(string $name): string
    {
        $normalized = NameNormalizer::normalize($name);

        if (preg_match(self::NORMALIZED, $normalized) !== 1) {
            throw new InvalidArgumentException("Invalid name in the name variants data: {$name}");
        }

        return $normalized;
    }
}
