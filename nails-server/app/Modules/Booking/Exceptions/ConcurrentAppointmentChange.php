<?php

namespace App\Modules\Booking\Exceptions;

use RuntimeException;

/**
 * Запис щойно змінили паралельно (перенесли на іншого майстра чи дату між читанням і блокуванням), і взяти lock-и
 * в єдиному порядку вже не вдалося. HTTP-шар відповідає 409 conflict: клієнт перечитує запис і повторює дію.
 */
final class ConcurrentAppointmentChange extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The appointment was changed concurrently.');
    }
}
