<?php

namespace App\Modules\Clients\Support;

/**
 * Латиниця → кирилиця для пошуку клієнток (арх. 8.5.5, п. 1): майстер може записати клієнтку латиницею або модель
 * передасть ім'я так («Lena», «Nadia», «Olena»). Правила — українська транслітерація (КМУ 2010) у зворотний бік із
 * поширеними відхиленнями (ya/ia, yu/iu, kh, zh, ts, ch, sh, shch, c → к, w → в, x → кс). Результат іде в той самий
 * NameNormalizer, тож «є/е» і апострофи вже байдужі.
 */
final class Transliteration
{
    /** Довші сполучення першими: strtr бере найдовший збіг. */
    private const array MAP = [
        'shch' => 'щ', 'sch' => 'щ',
        'zh' => 'ж', 'kh' => 'х', 'ts' => 'ц', 'ch' => 'ч', 'sh' => 'ш',
        'yu' => 'ю', 'iu' => 'ю', 'ya' => 'я', 'ia' => 'ія', 'ye' => 'є', 'ie' => 'іє', 'yi' => 'ї', 'yo' => 'ьо',
        'a' => 'а', 'b' => 'б', 'v' => 'в', 'h' => 'г', 'g' => 'г', 'd' => 'д', 'e' => 'е', 'z' => 'з', 'y' => 'и',
        'i' => 'і', 'j' => 'й', 'k' => 'к', 'l' => 'л', 'm' => 'м', 'n' => 'н', 'o' => 'о', 'p' => 'п', 'r' => 'р',
        's' => 'с', 't' => 'т', 'u' => 'у', 'f' => 'ф', 'c' => 'к', 'w' => 'в', 'x' => 'кс', 'q' => 'к',
    ];

    public static function hasLatin(string $value): bool
    {
        return preg_match('/[a-z]/i', $value) === 1;
    }

    public static function toCyrillic(string $value): string
    {
        $lower = mb_strtolower($value, 'UTF-8');
        // «ia» на початку слова — «я» (Iana → Яна), усередині — «ія» (Nadia → Надія).
        $lower = (string) preg_replace('/\bia/u', 'ya', $lower);
        $lower = (string) preg_replace('/\biu/u', 'yu', $lower);
        // «yo» після приголосної — «ьо» (Alyona → Альона), на початку слова — «йо».
        $lower = (string) preg_replace('/\byo/u', 'jo', $lower);

        return strtr($lower, self::MAP);
    }
}
