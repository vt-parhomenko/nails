<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\CreditGrant;
use App\Modules\Billing\Enums\LedgerEntryType;
use App\Modules\Billing\Support\CreditBalances;
use App\Modules\Billing\Support\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Разове поповнення поточного періоду (credits:grant, арх. 8.9, 14.7): запис grant із причиною й оператором, granted
 * зростає одразу. Згоряє разом із залишком 1 числа, як і місячний обсяг.
 */
final readonly class GrantCredits
{
    public function __construct(private CreditBalances $balances) {}

    public function handle(Connection $db, string $tenantId, int $credits, string $reason, string $createdBy, CarbonImmutable $now): CreditGrant
    {
        if ($credits <= 0) {
            throw new InvalidArgumentException('A grant must be positive.');
        }

        $balance = $this->balances->lock($db, $tenantId, $now);
        Ledger::addOnce($db, $tenantId, $balance->period, LedgerEntryType::Grant, $credits, 'grant:manual:'.Str::uuid7(), $createdBy, note: $reason);
        $after = $this->balances->grant($db, $tenantId, $balance, $credits);

        return new CreditGrant($after->period, $credits, $after->granted, $after->spent);
    }
}
