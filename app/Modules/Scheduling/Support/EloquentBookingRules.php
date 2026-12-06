<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Models\BookingRule;

final class EloquentBookingRules implements BookingRules
{
    public function confirmationMode(string $date): ConfirmationMode
    {
        return BookingRule::query()->defaults()->first()->confirmation_mode ?? ConfirmationMode::Manual;
    }
}
