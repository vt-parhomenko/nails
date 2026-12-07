<?php

namespace App\Modules\Booking\Data;

use App\Platform\Audit\ActorKind;

/**
 * Хто змінює запис (арх. 1.4, 4.6): актор журналів, його id (staff_id майстра, client_id клієнта; для системи — null)
 * і користувач, якщо дію виконано з API майстра (action_log.user_id, appointments.created_by_user_id).
 */
final readonly class AppointmentActor
{
    public function __construct(
        public ActorKind $kind,
        public ?string $id,
        public ?string $userId = null,
    ) {}

    public static function system(): self
    {
        return new self(ActorKind::System, null);
    }
}
