<?php

namespace App\Modules\Ops\Support;

use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\UsdAmount;
use App\Modules\Billing\Enums\RunBudget;
use InvalidArgumentException;

/**
 * Опції команд кредитів (credits:set-allowance, credits:grant): долари — десяткові рядки з крапкою, без float (арх. 8.9).
 */
final class CreditOptions
{
    /**
     * Нові значення поверх наявних.
     *
     * @param  array<string, mixed>  $changes  monthly, daily, turn, share, markup (рядки), sms (on|off)
     *
     * @throws InvalidArgumentException з текстом для оператора
     */
    public static function apply(AllowanceSettings $base, array $changes): AllowanceSettings
    {
        $budgets = $base->runBudgets;

        if (isset($changes['turn'])) {
            $budgets[RunBudget::MasterTurn->value] = self::usdOption($changes['turn'], '--per-turn-usd');
        }

        $sms = match ($changes['sms'] ?? null) {
            null => $base->smsEnabled,
            'on' => true,
            'off' => false,
            default => throw new InvalidArgumentException((string) __('ops.credits.invalid_sms')),
        };

        $monthly = isset($changes['monthly']) ? self::usdOption($changes['monthly'], '--monthly-usd') : $base->monthlyCredits;
        $daily = isset($changes['daily']) ? self::usdOption($changes['daily'], '--daily-ai-usd') : $base->dailyAiCap;

        try {
            return new AllowanceSettings(
                monthlyCredits: $monthly,
                dailyAiCap: $daily,
                clientAgentShare: isset($changes['share']) ? (string) $changes['share'] : $base->clientAgentShare,
                markup: isset($changes['markup']) ? (string) $changes['markup'] : $base->markup,
                runBudgets: $budgets,
                smsEnabled: $sms,
            );
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('ops.credits.invalid_range'));
        }
    }

    /**
     * Долари опції → кредити (мікродолари).
     *
     * @throws InvalidArgumentException з текстом для оператора
     */
    public static function usdOption(mixed $value, string $option): int
    {
        try {
            return UsdAmount::parse(is_string($value) ? $value : '')->micros;
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException((string) __('ops.credits.invalid_usd', ['option' => $option]));
        }
    }

    /** Кредити → «$10.00» для консолі (кредит = мікродолар собівартості × націнка). */
    public static function usd(int $credits): string
    {
        $sign = $credits < 0 ? '-' : '';
        $cents = intdiv(abs($credits) + 5_000, 10_000);

        return sprintf('%s$%d.%02d', $sign, intdiv($cents, 100), $cents % 100);
    }
}
