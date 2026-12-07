<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Actions\FinalizeUsageCost;
use App\Modules\Billing\Actions\RecordUsage;
use App\Modules\Billing\Actions\RefundUsage;
use App\Modules\Billing\Contracts\CostMeter;
use App\Modules\Billing\Data\AllowanceSettings;
use App\Modules\Billing\Data\RecordedUsage;
use App\Modules\Billing\Data\UsageCharge;
use App\Modules\Billing\Data\UsageRecord;
use App\Modules\Billing\Enums\RunBudget;
use App\Modules\Billing\Enums\UsageKind;
use App\Modules\Billing\Enums\UsagePurpose;
use App\Modules\Billing\Exceptions\DailyAiLimitExceeded;
use App\Modules\Billing\Exceptions\InsufficientCredits;
use App\Modules\Billing\Exceptions\SmsNotAllowed;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use RuntimeException;

/**
 * CostMeter на PostgreSQL (арх. 8.9): без резервів, перевірка під SELECT … FOR UPDATE балансу. Кожна операція — коротка
 * транзакція тенанта (TenantDb::run): усередині вже відкритої транзакції того самого тенанта вона вкладається, і тоді
 * блокування балансу тримається до її кінця, тож платний виклик ($call у meter()) не можна робити в транзакції.
 */
final readonly class DatabaseCostMeter implements CostMeter
{
    public function __construct(
        private TenantDb $tenantDb,
        private DatabaseManager $db,
        private CreditBalances $balances,
        private RecordUsage $recordUsage,
        private FinalizeUsageCost $finalizeUsage,
        private RefundUsage $refundUsage,
    ) {}

    public function check(string $tenantId, UsageCharge $charge): void
    {
        $refusal = $this->tenantDb->run($tenantId, fn (Connection $db): ?RuntimeException => $this->admit($db, $tenantId, $charge, CarbonImmutable::now()));

        // Позначки сповіщень про відмову закомічено разом із транзакцією; виняток — уже після неї.
        if ($refusal !== null) {
            throw $refusal;
        }
    }

    public function meter(string $tenantId, UsageCharge $charge, Closure $call): mixed
    {
        if ($this->db->connection(TenantDb::CONNECTION)->transactionLevel() > 0) {
            throw new LogicException('CostMeter::meter() makes a paid call and must run outside of a database transaction.');
        }

        $this->check($tenantId, $charge);
        $result = $call();
        $recorded = [];

        foreach ($result->usage as $usage) {
            if ($usage->tenantId !== $tenantId) {
                throw new LogicException('A metered call recorded usage of another tenant.');
            }

            $recorded[] = $this->record($usage);
        }

        if ($result->recorded !== null) {
            ($result->recorded)($recorded);
        }

        return $result->value;
    }

    public function record(UsageRecord $usage): RecordedUsage
    {
        return $this->tenantDb->run($usage->tenantId, fn (Connection $db): RecordedUsage => $this->recordUsage->handle($db, $usage, CarbonImmutable::now()));
    }

    public function finalize(string $tenantId, string $provider, string $externalId, int $costMicros): ?int
    {
        return $this->tenantDb->run($tenantId, fn (Connection $db): ?int => $this->finalizeUsage->handle($db, $tenantId, $provider, $externalId, $costMicros, CarbonImmutable::now()));
    }

    public function refund(string $tenantId, string $provider, string $externalId, string $reason): ?int
    {
        return $this->tenantDb->run($tenantId, fn (Connection $db): ?int => $this->refundUsage->handle($db, $tenantId, $provider, $externalId, $reason, CarbonImmutable::now()));
    }

    public function runBudget(string $tenantId, RunBudget $budget): int
    {
        $settings = $this->tenantDb->run(
            $tenantId,
            fn (Connection $db): ?AllowanceSettings => AllowanceRows::current($db, $tenantId, CarbonImmutable::now())?->settings,
        );

        return ($settings ?? AllowanceSettings::defaults())->runBudget($budget);
    }

    /**
     * Рішення перевірки (арх. 8.9, крок 1): null — виклик дозволено, інакше виняток відмови.
     */
    private function admit(Connection $db, string $tenantId, UsageCharge $charge, CarbonImmutable $now): ?RuntimeException
    {
        $balance = $this->balances->lock($db, $tenantId, $now);
        $allowance = AllowanceRows::current($db, $tenantId, $now)?->settings;

        if ($charge->kind === UsageKind::Sms && $allowance !== null && ! $allowance->smsEnabled) {
            return new SmsNotAllowed($tenantId);
        }

        $estimate = CreditMath::credits($charge->estimatedMicros, $allowance?->markupMilli() ?? 1000);

        if ($allowance === null || $balance->spent + $estimate > $balance->granted || $balance->remaining() <= 0) {
            $this->balances->refuse($db, $tenantId, $balance, withoutAllowance: $allowance === null);

            return new InsufficientCredits($tenantId);
        }

        if (! $charge->kind->isAi()) {
            return null;
        }

        $day = CreditCalendar::day($now);
        $daily = $this->balances->daily($db, $tenantId, $day);

        if ($allowance->dailyAiCap < $daily['ai'] + $estimate) {
            // Як і з балансом: «ліміт вичерпано» — лише коли від денного ліміту лишилася крихта (≤ 5 %), а не через
            // завелику оцінку одного виклику. GET /usage бачить ту саму позначку (ai_limit_alerted).
            if (CreditMath::critical($allowance->dailyAiCap, $daily['ai'])) {
                $this->balances->markDailyLimit($db, $tenantId, $day);
            }

            return new DailyAiLimitExceeded($tenantId);
        }

        if ($charge->purpose === UsagePurpose::ClientAgent && $allowance->clientAgentCap() < $daily['client_agent'] + $estimate) {
            return new DailyAiLimitExceeded($tenantId, clientAgentShare: true);
        }

        return null;
    }
}
