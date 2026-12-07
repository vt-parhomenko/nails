<?php

namespace App\Modules\Notifications\Events;

use App\Modules\Notifications\Enums\StaffNotificationType;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * У стрічці майстра з'явилося сповіщення (арх. 7.7, 9.3; задача 2.1.3) — після коміту: realtime notification.created у
 * топік користувача, щоб відкритий застосунок оновив стрічку й бейджі без push.
 */
final readonly class StaffNotificationCreated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $notificationId,
        public StaffNotificationType $type,
    ) {}
}
