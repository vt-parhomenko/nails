<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Models\BookingRule;

final class EloquentBookingRules implements BookingRules
{
    public function confirmationMode(string $date): ConfirmationMode
    {
        return BookingRule::query()->defaults()->first()->confirmation_mode ?? ConfirmationMode::Manual;
    }

    public function clientWindow(): ?BookingWindow
    {
        $rules = BookingRule::query()->defaults()->first();

        // У дефолтному рядку обидва поля обов'язкові (CHECK, арх. 4.12), тож (int) лише звужує тип.
        return $rules === null ? null : new BookingWindow((int) $rules->min_lead_minutes, (int) $rules->horizon_days);
    }
}
