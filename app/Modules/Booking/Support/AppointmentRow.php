<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\AppointmentStatus;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * Рядок appointments, як його бачать Actions зміни запису (AppointmentRows).
 */
final readonly class AppointmentRow
{
    public function __construct(
        public string $id,
        public string $staffId,
        public string $clientId,
        public AppointmentStatus $status,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public int $bufferBeforeMin,
        public int $bufferAfterMin,
        public int $totalDurationMin,
        public int $totalPriceAmount,
        public ?int $finalPriceAmount,
        public ?string $staffNote,
        public bool $outsideHours,
        public bool $hasManageCode,
        public ?string $cancelledBy,
        public ?string $cancelReason,
        public int $version,
    ) {}

    public static function fromDatabase(stdClass $row): self
    {
        return new self(
            id: (string) $row->id,
            staffId: (string) $row->staff_id,
            clientId: (string) $row->client_id,
            status: AppointmentStatus::from((string) $row->status),
            startsAt: CarbonImmutable::createFromTimestampUTC((int) $row->starts_epoch),
            endsAt: CarbonImmutable::createFromTimestampUTC((int) $row->ends_epoch),
            bufferBeforeMin: (int) $row->buffer_before_min,
            bufferAfterMin: (int) $row->buffer_after_min,
            totalDurationMin: (int) $row->total_duration_min,
            totalPriceAmount: (int) $row->total_price_amount,
            finalPriceAmount: $row->final_price_amount === null ? null : (int) $row->final_price_amount,
            staffNote: $row->staff_note === null ? null : (string) $row->staff_note,
            outsideHours: (bool) $row->outside_hours,
            hasManageCode: (bool) $row->has_manage_code,
            cancelledBy: $row->cancelled_by === null ? null : (string) $row->cancelled_by,
            cancelReason: $row->cancel_reason === null ? null : (string) $row->cancel_reason,
            version: (int) $row->version,
        );
    }

    /** Локальна дата початку в поясі тенанта (Y-m-d): ключ advisory-lock майстер-дня. */
    public function localDate(string $timezone): string
    {
        return $this->startsAt->setTimezone($timezone)->toDateString();
    }

    /**
     * Стан для action_log (before/after): час, майстер, статус, тривалість і ціна, без ПД клієнта.
     *
     * @return array<string, mixed>
     */
    public function state(): array
    {
        return [
            'status' => $this->status->value,
            'staff_id' => $this->staffId,
            'starts_at' => $this->startsAt->toIso8601String(),
            'ends_at' => $this->endsAt->toIso8601String(),
            'buffer_before_min' => $this->bufferBeforeMin,
            'buffer_after_min' => $this->bufferAfterMin,
            'total_duration_min' => $this->totalDurationMin,
            'total_price_amount' => $this->totalPriceAmount,
            'final_price_amount' => $this->finalPriceAmount,
            'outside_hours' => $this->outsideHours,
        ];
    }
}
