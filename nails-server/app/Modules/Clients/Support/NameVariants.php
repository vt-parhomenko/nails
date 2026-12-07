<?php

namespace App\Modules\Clients\Support;

use Illuminate\Database\Connection;
use stdClass;

/**
 * Розгортання імені через довідник name_variants (арх. 8.5.5): «лена» → канон «олена» → усі його форми
 * («альона», «оленка», «елена»…). Форма, що належить кільком іменам («ксюша»), дає форми всіх.
 */
final class NameVariants
{
    /**
     * Нормалізоване слово й усі форми його канонічних імен, разом із самими канонами.
     *
     * @return list<string>
     */
    public static function formsOf(Connection $db, string $token): array
    {
        $rows = $db->select(<<<'SQL'
            with canon(name) as (
              select canonical from name_variants where variant = ?
              union select ?::text
            )
            select variant as name from name_variants where canonical in (select name from canon)
            union select name from canon
            SQL, [$token, $token]);

        $forms = array_map(static fn (stdClass $row): string => (string) $row->name, $rows);
        sort($forms);

        return array_values(array_unique($forms));
    }

    /**
     * Канонічні імена, формою яких є слово («лена» → «олена»), без самого слова.
     *
     * @return list<string>
     */
    public static function canonicalsOf(Connection $db, string $token): array
    {
        $rows = $db->select('select distinct canonical from name_variants where variant = ? order by canonical', [$token]);

        return array_values(array_map(static fn (stdClass $row): string => (string) $row->canonical, $rows));
    }
}
