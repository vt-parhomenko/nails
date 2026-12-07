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
 * Позначити запис виконаним: confirmed → completed (арх. 4.6) — лише після його початку. final_price_amount —
 * фактична сума (за замовчуванням — сума запису): за нею рахується виручка (арх. 7.4, статистика 1.2.10).
 * Автозавершення через 12 год після кінця (AutocompleteAppointments) — та сама дія від актора system.
 */
#[Scoped]
final readonly class CompleteAppointment
{
    public function __construct(private StatusTransition $transition) {}

    /**
     * @param  int|null  $finalPriceAmount  копійки; null — як total_price_amount запису
     * @param  bool  $automatic  автозавершення планувальником (у даних події історії)
     *
     * @throws AppointmentNotFound
     * @throws ConcurrentAppointmentChange
     * @throws InvalidStatusTransition
     * @throws VersionConflict
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $appointmentId,
        AppointmentActor $actor,
        ?int $expectedVersion = null,
        ?int $finalPriceAmount = null,
        bool $automatic = false,
    ): void {
        $now = CarbonImmutable::now();

        $this->transition->apply($db, $tenantId, $appointmentId, AppointmentStatus::Completed, AppointmentEventType::Completed,
            'appointment.complete', $actor, $expectedVersion,
            eventData: $automatic ? ['automatic' => true] : [],
            prepare: static function (AppointmentRow $row) use ($now, $finalPriceAmount): array {
                if ($row->startsAt->greaterThan($now)) {
                    throw new InvalidStatusTransition($row->status, 'appointments.not_started');
                }

                $price = $finalPriceAmount ?? $row->totalPriceAmount;

                return [
                    'columns' => ['final_price_amount' => $price],
                    'before' => ['final_price_amount' => $row->finalPriceAmount],
                    'after' => ['final_price_amount' => $price],
                ];
            },
        );
    }
}
