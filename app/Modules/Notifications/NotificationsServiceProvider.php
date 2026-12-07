<?php

namespace App\Modules\Notifications;

use App\Modules\Ai\Events\AgentOutputBlocked;
use App\Modules\Ai\Events\CostReconciliationMismatch;
use App\Modules\Ai\Events\ModelParamsMismatched;
use App\Modules\Ai\Events\OpenRouterCreditsExhausted;
use App\Modules\Billing\Events\CreditsExhausted;
use App\Modules\Billing\Events\CreditsLow;
use App\Modules\Billing\Events\CreditUsageThresholdReached;
use App\Modules\Billing\Events\DailyAiLimitReached;
use App\Modules\Notifications\Contracts\StaffPush;
use App\Modules\Notifications\Events\StaffNotificationCreated;
use App\Modules\Notifications\Listeners\AiAlerts;
use App\Modules\Notifications\Listeners\CreditAlerts;
use App\Modules\Notifications\Listeners\PublishNotificationCreated;
use App\Modules\Notifications\Support\LogStaffPush;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Модуль Notifications (арх. 3.2, 9.3): стрічка сповіщень майстра (staff_notifications), push і алерти власнику системи.
 * З задачі 1.5.1 — сповіщення про кредити й звіт про витрати, з 1.5.2 — алерти шлюзу OpenRouter; з 2.1.3 — сповіщення
 * учасникам, що бачать розмову (inbox.attention), realtime notification.created і push лише за прапорцем
 * notifications.push.enabled; outbox клієнтам, нагадування й тихі години — етап 2, FCM і API стрічки — задача 1.4.6.
 */
final class NotificationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // До FCM (1.4.6) push лише пишеться в журнал (і лише з notifications.push.enabled); запис у стрічці й realtime є вже зараз.
        $this->app->bind(StaffPush::class, LogStaffPush::class);
    }

    public function boot(): void
    {
        // Нове сповіщення в стрічці — notification.created у топік користувача (арх. 7.7; задача 2.1.3).
        Event::listen(StaffNotificationCreated::class, PublishNotificationCreated::class);
        Event::listen(CreditsLow::class, CreditAlerts::class);
        Event::listen(CreditsExhausted::class, CreditAlerts::class);
        Event::listen(CreditUsageThresholdReached::class, CreditAlerts::class);
        Event::listen(DailyAiLimitReached::class, CreditAlerts::class);
        // Шлюз OpenRouter (задача 1.5.2): ланцюжки моделей, 402, звірка витрат — власнику системи.
        Event::listen(ModelParamsMismatched::class, AiAlerts::class);
        Event::listen(OpenRouterCreditsExhausted::class, AiAlerts::class);
        Event::listen(CostReconciliationMismatch::class, AiAlerts::class);
        // Агент майстра (задача 1.5.8): canary-токен у відповіді моделі — власнику системи.
        Event::listen(AgentOutputBlocked::class, AiAlerts::class);
    }
}
