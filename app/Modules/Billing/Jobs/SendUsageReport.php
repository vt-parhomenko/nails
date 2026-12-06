<?php

namespace App\Modules\Billing\Jobs;

use App\Modules\Billing\Actions\RolloverCreditPeriod;
use App\Modules\Billing\Contracts\CreditUsage;
use App\Modules\Billing\Data\UsageShares;
use App\Modules\Billing\Support\CreditCalendar;
use App\Modules\Notifications\Actions\NotifyTenantOwners;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Enums\StaffNotificationType;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Звіт про витрати майстру (reports:usage-staff, арх. 9.5; припущення ТЗ «звіт про витрати — майстру в додаток»): запис
 * у стрічці сповіщень і push usage.report власниці тенанта (соло-майстер і є власницею) — залишок кредитів і частки AI,
 * SMS та інших послуг лише у відсотках, без сум у гривнях чи доларах. Щотижневий — за поточний місяць, 1 числа —
 * підсумок минулого. Повтор того самого звіту того самого дня не дублюється (dedupe_key).
 */
final class SendUsageReport implements ShouldQueue, TenantJob
{
    use Queueable;

    public const string WEEKLY = 'weekly';

    public const string MONTHLY = 'monthly';

    public function __construct(
        public readonly string $tenant,
        public readonly string $kind,
        /** Доба звіту за Києвом (Y-m-d): від неї рахується період, вона ж — ключ «один звіт на добу». */
        public readonly string $day,
    ) {
        $this->onQueue('notifications');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(CreditUsage $usage, RolloverCreditPeriod $rollover, NotifyTenantOwners $notify, DatabaseManager $db): void
    {
        $connection = $db->connection(TenantDb::CONNECTION);
        $monthly = $this->kind === self::MONTHLY;
        $current = CreditCalendar::period(CarbonImmutable::parse($this->day, CreditCalendar::timezone()));

        // Звіт за поточний місяць — з уже нарахованим обсягом, навіть якщо credits:rollover ще не дійшов до тенанта.
        $rollover->handle($connection, $this->tenant, CarbonImmutable::now());
        $shares = $usage->shares($this->tenant, $monthly ? CreditCalendar::previousPeriod($current) : $current);

        if ($shares === null) {
            return;
        }

        $notify->handle($connection, $this->tenant, $this->notice($shares, $monthly));
    }

    private function notice(UsageShares $shares, bool $monthly): StaffNotice
    {
        $month = (string) __('billing.months.'.CreditCalendar::month($shares->period));
        $params = [
            'month' => $month,
            'remaining' => $shares->remainingPercent,
            'used' => $shares->usedPercent,
            'ai' => $shares->aiPercent,
            'sms' => $shares->smsPercent,
            'other' => $shares->otherPercent,
        ];
        $key = $monthly ? 'billing.report.monthly' : 'billing.report.weekly';
        $body = (string) __("{$key}.body", $params);

        if ($shares->otherPercent > 0) {
            $body .= ' '.__('billing.report.other', $params);
        }

        return new StaffNotice(
            type: StaffNotificationType::UsageReport,
            title: (string) __("{$key}.title", $params),
            body: $body,
            data: [
                'kind' => $this->kind,
                'period' => substr($shares->period, 0, 7),
                'remaining_percent' => $shares->remainingPercent,
                'used_percent' => $shares->usedPercent,
                'ai_percent' => $shares->aiPercent,
                'sms_percent' => $shares->smsPercent,
                'other_percent' => $shares->otherPercent,
            ],
            dedupeKey: "usage.report:{$this->kind}:{$this->day}",
        );
    }
}
