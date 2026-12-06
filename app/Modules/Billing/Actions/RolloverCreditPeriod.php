<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\CreditCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Перехід тенанта в новий період (credits:rollover щодня о 00:05, арх. 8.9, 9.5): 1 числа залишок минулого місяця
 * згорає (expiry), обсяг чинного ліміту нараховується (grant). Ідемпотентно: баланс уже в поточному періоді — нічого.
 * Той самий перехід ліниво робить і перевірка перед платним викликом (CreditBalances::lock()).
 */
final readonly class RolloverCreditPeriod
{
    public function __construct(private CreditBalances $balances) {}

    /**
     * @return bool чи був перехід
     */
    public function handle(Connection $db, string $tenantId, CarbonImmutable $now): bool
    {
        $before = $db->table('credit_balances')->where('tenant_id', $tenantId)->value('period');

        if ($before === null || (string) $before >= CreditCalendar::period($now)) {
            return false;
        }

        $this->balances->lock($db, $tenantId, $now);

        return true;
    }
}
