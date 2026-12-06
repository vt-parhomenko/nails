<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Enums\AppointmentStatus;
use App\Modules\Booking\Exceptions\AppointmentNotFound;
use App\Modules\Booking\Exceptions\ConcurrentAppointmentChange;
use App\Modules\Booking\Exceptions\InvalidStatusTransition;
use App\Modules\Booking\Support\AppointmentRow;
use App\Modules\Booking\Support\StatusTransition;
use App\Platform\Support\VersionConflict;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;

/**
 * Клієнт не прийшов: confirmed → no_show (арх. 4.6) — лише після початку запису. Неявки видно в статистиці (1.2.10).
 */
#[Scoped]
final readonly class MarkAppointmentNoShow
{
    public function __construct(private StatusTransition $transition) {}

    /**
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidStatusTransition
     * @throws VersionConflict
     */
    public function handle(Connection $db, string $tenantId, string $appointmentId, AppointmentActor $actor, ?int $expectedVersion = null): void
    {
        $now = CarbonImmutable::now();

        $this->transition->apply($db, $tenantId, $appointmentId, AppointmentStatus::NoShow, AppointmentEventType::NoShow,
            'appointment.no_show', $actor, $expectedVersion,
            prepare: static function (AppointmentRow $row) use ($now): array {
                if ($row->startsAt->greaterThan($now)) {
                    throw new InvalidStatusTransition($row->status, 'appointments.not_started');
                }

                return [];
            },
        );
    }
}
