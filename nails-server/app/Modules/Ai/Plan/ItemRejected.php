<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\ItemValidation;
use RuntimeException;

/**
 * Пункт плану не можна виконати (conflict: слот зайнято, запис уже змінено, відкат неможливий) або бракує даних
 * (needs_input) — очікувана відмова доменної Action у прогоні, а не збій. $alternatives — найближчий вільний час.
 */
final class ItemRejected extends RuntimeException
{
    /**
     * @param  list<array{start: string, date: string, time: string, recommended: bool}>  $alternatives
     */
    public function __construct(
        public readonly ItemValidation $status,
        public readonly string $problemCode,
        public readonly string $text,
        public readonly array $alternatives = [],
    ) {
        parent::__construct($problemCode);
    }

    /**
     * @param  list<array{start: string, date: string, time: string, recommended: bool}>  $alternatives
     */
    public static function conflict(string $code, string $text, array $alternatives = []): self
    {
        return new self(ItemValidation::Conflict, $code, $text, $alternatives);
    }
}
