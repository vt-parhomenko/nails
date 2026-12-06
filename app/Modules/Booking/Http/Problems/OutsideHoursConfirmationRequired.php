<?php

namespace App\Modules\Booking\Http\Problems;

use App\Platform\Http\Problems\ApiProblem;

/**
 * 422 outside_hours_confirmation_required (арх. 6.1, 7.11): майстер ставить чи переносить запис поза своїм робочим
 * часом без явного підтвердження. Повтор того самого запиту з `outside_hours: true` проходить.
 */
final class OutsideHoursConfirmationRequired extends ApiProblem
{
    public const int STATUS = 422;

    public const string CODE = 'outside_hours_confirmation_required';

    public function __construct()
    {
        parent::__construct(self::STATUS, self::CODE, detail: __('appointments.outside_hours_detail'));
    }
}
