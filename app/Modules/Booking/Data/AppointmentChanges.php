<?php

namespace App\Modules\Booking\Data;

/**
 * Зміни запису за семантикою PATCH (PATCH /appointments/{id}, задача 1.2.5): нотатка майстра й фактична сума
 * виконаного запису. Прапорці *Set — чи поле передано взагалі (null у staffNote — прибрати нотатку).
 */
final readonly class AppointmentChanges
{
    public function __construct(
        public bool $staffNoteSet = false,
        public ?string $staffNote = null,
        public bool $finalPriceSet = false,
        public ?int $finalPriceAmount = null,
    ) {}

    public function isEmpty(): bool
    {
        return ! $this->staffNoteSet && ! $this->finalPriceSet;
    }
}
