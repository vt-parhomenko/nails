<?php

use App\Modules\Billing\Data\UsdAmount;
use App\Modules\Billing\Enums\CreditState;
use App\Modules\Billing\Support\CreditMath;
use App\Modules\Billing\Support\Decimal;

/*
 * Арифметика кредитів без float (арх. 8.9, задача 1.5.1).
 */

it('scales exact decimals to integers, rounding up only when asked', function (string $value, int $scale, bool $up, int $expected) {
    expect(Decimal::scaled($value, $scale, $up))->toBe($expected);
})->with([
    ['10', 6, false, 10_000_000],
    ['0.05', 6, false, 50_000],
    ['0.0000001', 12, false, 100_000],
    ['0.0000000833333333333333', 12, false, 83_333],
    ['0.0000000833333333333333', 12, true, 83_334],
    ['0.0000611111111111', 12, true, 61_111_112],
    ['1.5', 3, false, 1_500],
    ['0', 6, true, 0],
    ['45.1116', 6, false, 45_111_600],
]);

it('rejects what is not a non-negative plain decimal', function (string $value) {
    expect(Decimal::isValid($value))->toBeFalse()
        ->and(fn () => Decimal::scaled($value, 6))->toThrow(InvalidArgumentException::class);
})->with(['-1', '1e-7', '0,5', '.5', '01', '', ' 1', 'abc']);

it('compares, formats and reads JSON numbers exactly', function () {
    expect(Decimal::max(['0.0000001', '0.0000002', '0.00000015']))->toBe('0.0000002')
        ->and(Decimal::compare('10', '9.99'))->toBe(1)
        ->and(Decimal::compare('0.10', '0.1'))->toBe(0)
        ->and(Decimal::format(50_000, 6))->toBe('0.05')
        ->and(Decimal::format(1_650_000, 6))->toBe('1.65')
        ->and(Decimal::fromJson(45.1116))->toBe('45.1116')
        ->and(Decimal::fromJson('0.0000005'))->toBe('0.0000005')
        ->and(Decimal::fromJson(3))->toBe('3')
        ->and(Decimal::fromJson('-1'))->toBeNull()
        ->and(Decimal::fromJson(-0.5))->toBeNull()
        ->and(Decimal::fromJson(null))->toBeNull();
});

it('charges credits with the markup, rounded up', function () {
    expect(CreditMath::credits(1_001, 1_000))->toBe(1_001)
        ->and(CreditMath::credits(1_001, 1_500))->toBe(1_502)
        ->and(CreditMath::credits(1, 1_000))->toBe(1)
        ->and(CreditMath::credits(0, 1_500))->toBe(0)
        ->and(UsdAmount::parse('0.05')->micros)->toBe(50_000)
        ->and(fn () => UsdAmount::parse('0.0000001'))->toThrow(InvalidArgumentException::class)
        ->and(UsdAmount::format(1_234_567))->toBe('$1.234567');
});

it('shows the remaining percent and the state without hiding the last crumb', function (int $spent, int $percent, CreditState $state) {
    expect(CreditMath::remainingPercent(1_000_000, $spent))->toBe($percent)
        ->and(CreditMath::state(1_000_000, $spent))->toBe($state);
})->with([
    [0, 100, CreditState::Ok],
    [799_999, 20, CreditState::Ok],
    [800_000, 20, CreditState::Low],
    [950_000, 5, CreditState::Critical],
    [999_999, 1, CreditState::Critical],
    [1_000_000, 0, CreditState::Exhausted],
    [1_500_000, 0, CreditState::Exhausted],
]);

it('finds the deepest passed threshold for the master and the highest for the owner', function () {
    expect(CreditMath::remainingLevel(1_000, 790, [20, 5, 0]))->toBeNull()
        ->and(CreditMath::remainingLevel(1_000, 800, [20, 5, 0]))->toBe(20)
        ->and(CreditMath::remainingLevel(1_000, 999, [20, 5, 0]))->toBe(5)
        ->and(CreditMath::remainingLevel(1_000, 1_000, [20, 5, 0]))->toBe(0)
        ->and(CreditMath::remainingLevel(0, 0, [20, 5, 0]))->toBe(0)
        ->and(CreditMath::usedLevel(1_000, 799, [80, 95, 100]))->toBeNull()
        ->and(CreditMath::usedLevel(1_000, 960, [80, 95, 100]))->toBe(95)
        ->and(CreditMath::usedLevel(1_000, 1_200, [80, 95, 100]))->toBe(100)
        ->and(CreditMath::sharePercent(1_800_000, 10_000_000))->toBe(18)
        ->and(CreditMath::sharePercent(5, 1_000))->toBe(1)
        ->and(CreditMath::sharePercent(4, 1_000))->toBe(0);
});
