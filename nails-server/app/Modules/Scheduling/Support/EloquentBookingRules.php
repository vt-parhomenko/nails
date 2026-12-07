<?php

namespace App\Modules\Scheduling\Support;

use App\Modules\Scheduling\Contracts\BookingRules;
use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Scheduling\Data\EffectiveBookingRules;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use App\Modules\Scheduling\Models\BookingRule;

final readonly class EloquentBookingRules implements BookingRules
{
    public function __construct(private EffectiveRules $rules) {}

    public function confirmationMode(string $date): ConfirmationMode
    {
        // Ефективні правила дати запису: період із ручним підтвердженням діє лише на свої дати (задача 1.2.3).
        return $this->rules->forDate($date)->confirmationMode ?? ConfirmationMode::Manual;
    }

    public function forDate(string $date): ?EffectiveBookingRules
    {
        return $this->rules->forDate($date);
    }

    public function clientWindow(): ?BookingWindow
    {
        $rules = BookingRule::query()->defaults()->first();

        // У дефолтному рядку обидва поля обов'язкові (CHECK, арх. 4.12), тож (int) лише звужує тип.
        return $rules === null ? null : new BookingWindow(
            minLeadMinutes: (int) $rules->min_lead_minutes,
            horizonDays: (int) $rules->horizon_days,
            allowAnyStaff: (bool) $rules->allow_any_staff,
        );
    }
}
