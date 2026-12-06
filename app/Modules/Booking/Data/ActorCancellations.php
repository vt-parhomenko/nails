<?php

namespace App\Modules\Booking\Data;

use App\Platform\Audit\ActorKind;

/**
 * Скільки записів періоду скасував актор (appointments.cancelled_by, задача 1.2.10).
 */
final readonly class ActorCancellations
{
    public function __construct(
        public ActorKind $actor,
        public int $appointments,
    ) {}
}
