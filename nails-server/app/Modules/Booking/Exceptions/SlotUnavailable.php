<?php

namespace App\Modules\Booking\Exceptions;

use App\Modules\Booking\Data\SlotOption;
use RuntimeException;

/**
 * Обраний час уже недоступний (арх. 6.5, кроки 5–6): повторна перевірка під lock не знайшла вікна або EXCLUDE
 * відхилив вставку (23P01), чи стався дедлок (40P01). Разом — найближчі вільні вікна.
 */
final class SlotUnavailable extends RuntimeException
{
    /**
     * @param  list<SlotOption>  $alternatives
     */
    public function __construct(public readonly array $alternatives)
    {
        parent::__construct('The requested slot is not available.');
    }
}
