<?php

namespace App\Modules\Ai\Enums;

/**
 * Результат пробного прогону пункту (action_items.validation_status, арх. 8.5.4): ok; warning — виконати можна (поза
 * графіком, чорний список, ще запис того ж дня, записи лишаються в закритому часі); needs_input — треба обрати
 * клієнтку чи інший час; conflict — виконати не можна (слот зайнято, запис уже змінено). «Підтвердити» активна, коли
 * серед увімкнених пунктів немає needs_input і conflict.
 */
enum ItemValidation: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case NeedsInput = 'needs_input';
    case Conflict = 'conflict';

    public function blocksConfirm(): bool
    {
        return $this === self::NeedsInput || $this === self::Conflict;
    }

    /** Гірший із двох станів (conflict > needs_input > warning > ok). */
    public function worst(self $other): self
    {
        return $this->rank() >= $other->rank() ? $this : $other;
    }

    private function rank(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warning => 1,
            self::NeedsInput => 2,
            self::Conflict => 3,
        };
    }
}
