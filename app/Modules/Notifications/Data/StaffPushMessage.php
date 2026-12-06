<?php

namespace App\Modules\Notifications\Data;

use App\Modules\Notifications\Enums\StaffNotificationType;

/**
 * Push майстру про запис стрічки (арх. 9.3): data-повідомлення FCM, яке застосунок сам перетворює на сповіщення.
 */
final readonly class StaffPushMessage
{
    /**
     * @param  array<string, scalar|null>  $data
     */
    public function __construct(
        public string $tenantId,
        public string $userId,
        public string $notificationId,
        public StaffNotificationType $type,
        public string $title,
        public string $body,
        public array $data,
    ) {}
}
