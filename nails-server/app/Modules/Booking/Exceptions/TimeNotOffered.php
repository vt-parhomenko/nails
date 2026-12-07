<?php

namespace App\Modules\Booking\Exceptions;

use App\Modules\Booking\Data\SlotOption;
use RuntimeException;

/**
 * Обраний клієнтом час вільний, але серед вікон, які йому пропонуються, його немає (арх. 6.2, 7.13): ущільнення,
 * мінімальний час до запису, горизонт, не той крок сітки, поза графіком чи послугу вже ніхто не виконує. Ніхто цей
 * час не займав, тож це не SlotUnavailable («щойно зайняли»). Разом — найближчі вікна, які пропонуються.
 */
final class TimeNotOffered extends RuntimeException
{
    /**
     * @param  list<SlotOption>  $alternatives
     */
    public function __construct(public readonly array $alternatives)
    {
        parent::__construct('The requested time is not offered for online booking.');
    }
}
