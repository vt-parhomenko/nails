<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Support\CreditMath;
use App\Modules\Billing\Support\Decimal;
use InvalidArgumentException;

/**
 * Сума в доларах, введена людиною ('10', '0.05'; до 6 знаків після крапки), — у мікродолари без float (консоль оператора).
 * Кредити рахуються так само: долар кредитів = 10⁶ кредитів (арх. 8.9).
 */
final readonly class UsdAmount
{
    private function __construct(public int $micros) {}

    /**
     * @throws InvalidArgumentException не невід'ємне десяткове число з крапкою чи понад 6 знаків після неї
     */
    public static function parse(string $value): self
    {
        if (! Decimal::isValid($value) || strlen(explode('.', $value)[1] ?? '') > 6) {
            throw new InvalidArgumentException("Not a dollar amount: [{$value}].");
        }

        return new self(CreditMath::usdToMicros($value));
    }

    /** Мікродолари → '$0.050000' (точно). */
    public static function format(int $micros): string
    {
        return CreditMath::formatUsd($micros);
    }
}
