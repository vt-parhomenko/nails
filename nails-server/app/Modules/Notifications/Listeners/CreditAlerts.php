<?php

namespace App\Modules\Notifications\Listeners;

use App\Modules\Billing\Events\CreditsExhausted;
use App\Modules\Billing\Events\CreditsLow;
use App\Modules\Billing\Events\CreditUsageThresholdReached;
use App\Modules\Billing\Events\DailyAiLimitReached;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Enums\StaffNotificationType;
use App\Modules\Notifications\Jobs\AlertSystemOwner;
use App\Modules\Notifications\Jobs\NotifyOwners;
use Illuminate\Contracts\Bus\Dispatcher;

/**
 * Сповіщення про кредити (арх. 8.9, 9.3): майстру (у студії — власниці) — credits.low на 20 %, 5 % і 0 % залишку та
 * один раз на добу про денний ліміт AI; власнику системи — 80 %, 95 % і 100 % використання та денний ліміт. Слухач
 * синхронний і лише ставить задачі (арх. 3.2); «один раз за період / добу» тримає сам облік під блокуванням балансу
 * (credit_balances, credit_daily_usage; поповнення знову «озброює» поріг), денний ліміт — ще й dedupe_key стрічки.
 */
final readonly class CreditAlerts
{
    public function __construct(private Dispatcher $bus) {}

    public function handle(CreditsLow|CreditsExhausted|CreditUsageThresholdReached|DailyAiLimitReached $event): void
    {
        match (true) {
            $event instanceof CreditsLow => $this->bus->dispatch(new NotifyOwners($event->tenantId, new StaffNotice(
                type: StaffNotificationType::CreditsLow,
                title: (string) __('notifications.credits.low_title'),
                body: (string) __('notifications.credits.low_body', ['percent' => $event->remainingPercent]),
                data: ['reason' => 'balance', 'remaining_percent' => $event->remainingPercent],
            ))),
            $event instanceof CreditsExhausted => $this->bus->dispatch(new NotifyOwners($event->tenantId, new StaffNotice(
                type: StaffNotificationType::CreditsLow,
                title: (string) __('notifications.credits.exhausted_title'),
                body: (string) __('notifications.credits.exhausted_body'),
                data: ['reason' => 'balance', 'remaining_percent' => 0],
            ))),
            $event instanceof CreditUsageThresholdReached => $this->bus->dispatch(new AlertSystemOwner($event->tenantId, 'usage', [
                'percent' => $event->usedPercent,
                'period' => substr($event->period, 0, 7),
            ])),
            $event instanceof DailyAiLimitReached => $this->dailyLimit($event),
        };
    }

    private function dailyLimit(DailyAiLimitReached $event): void
    {
        $this->bus->dispatch(new NotifyOwners($event->tenantId, new StaffNotice(
            type: StaffNotificationType::CreditsLow,
            title: (string) __('notifications.credits.daily_title'),
            body: (string) __('notifications.credits.daily_body'),
            data: ['reason' => 'ai_daily_limit', 'day' => $event->day],
            dedupeKey: "credits.daily:{$event->day}",
        )));
        $this->bus->dispatch(new AlertSystemOwner($event->tenantId, 'daily', ['day' => $event->day]));
    }
}
