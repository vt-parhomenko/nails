<?php

namespace App\Platform\Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * Момент часу у вхідних даних API (арх. 7.1): ISO 8601 зі зсувом (`+02:00`, `+0200` або `Z`), із секундами або без.
 * Неіснуючі дата чи час (31.02, 25:00) не приймаються, а не «перекочуються» на інший день.
 */
final class IsoMoment
{
    public const string PATTERN = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(Z|[+-]\d{2}:?\d{2})$/D';

    /**
     * Момент у UTC або null, якщо формат не той чи дата й час неіснуючі.
     */
    public static function parse(string $value): ?CarbonImmutable
    {
        if (preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }

        // Шаблон гарантує щонайменше «YYYY-MM-DDTHH:MM» і зсув: двокрапка на позиції 16 — є секунди.
        $format = $value[16] === ':' ? '!Y-m-d\TH:i:sP' : '!Y-m-d\TH:iP';
        $parsed = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();

        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return CarbonImmutable::instance($parsed)->setTimezone('UTC');
    }
}
