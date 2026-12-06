<?php

namespace App\Modules\Booking\Contracts;

use App\Modules\Booking\Data\AppointmentSelection;

/**
 * Вибір запису для модуля Scheduling (арх. 3.2, правило 2): вікна перенесення за посиланням /b/{code} рахуються для
 * тих самих послуг і майстра без самого запису (exclude_appointment_id, арх. 6.2; задача 1.3.3). Викликається в
 * транзакції тенанта.
 */
interface AppointmentSelections
{
    /** null — запису немає серед записів тенанта. */
    public function of(string $appointmentId): ?AppointmentSelection;
}
