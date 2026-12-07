<?php

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\MeteredCall;
use App\Modules\Billing\Data\RecordedUsage;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\SmsNotAllowed;
use App\Modules\Billing\Exceptions\UsageCostUnknown;
use Closure;

/**
 * Шлях кожного платного виклику (арх. 8.0 п. 5, 8.9): перевірка лімітів → виклик → факт.
 *
 * - check() — одна коротка транзакція тенанта: баланс періоду під SELECT … FOR UPDATE і денні витрати; виклик
 *   дозволено, якщо spent + est ≤ granted, денний ліміт AI (і частка клієнтського агента) з est не перевищено, SMS
 *   увімкнено. Резерв не зберігається, тож паралельні виклики можуть перевищити ліміт щонайбільше на суму est викликів у
 *   польоті; жорстка межа — ліміт ключа OpenRouter (1.5.2).
 * - record() — usage_events і credit_ledger в одній транзакції, далі spent і денні витрати; повтор того самого
 *   (provider, external_id) не списує вдруге.
 * - meter() — check → $call() → record() кожного факту; $call() виконується поза транзакціями (зовнішній API не тримає
 *   блокування балансу).
 *
 * Створюється заново на кожну задачу (арх. 3.2, правило 6).
 */
interface CostMeter
{
    /**
     * @throws InsufficientCredits
     * @throws DailyAiLimitExceeded
     * @throws SmsNotAllowed
     */
    public function check(string $tenantId, UsageCharge $charge): void;

    /**
     * @template TValue
     *
     * @param  Closure(): MeteredCall<TValue>  $call
     * @return TValue
     *
     * @throws InsufficientCredits
     * @throws DailyAiLimitExceeded
     * @throws SmsNotAllowed
     * @throws UsageCostUnknown
     */
    public function meter(string $tenantId, UsageCharge $charge, Closure $call): mixed;

    /**
     * @throws UsageCostUnknown
     */
    public function record(UsageRecord $usage): RecordedUsage;

    /**
     * Оцінку (cost_status = estimated) — у фактичну вартість (арх. 8.9, крок 5): один раз, різниця — запис adjustment.
     *
     * @return int|null на скільки кредитів змінилося списання; null — такого факту немає або він уже фактичний
     */
    public function finalize(string $tenantId, string $provider, string $externalId, int $costMicros): ?int;

    /**
     * Повернути кредити за факт (SMS із фінальним статусом Rejected, Failed, Cancelled — етап 2, арх. 8.9): один раз.
     *
     * @return int|null скільки кредитів повернуто; null — такого факту немає або його вже повернуто
     */
    public function refund(string $tenantId, string $provider, string $externalId, string $reason): ?int;

    /** Бюджет одного ходу тенанта в мікродоларах собівартості (credit_allowances.run_budgets; без ліміту — типовий). */
    public function runBudget(string $tenantId, RunBudget $budget): int;
}
