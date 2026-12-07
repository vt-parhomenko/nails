<?php

namespace App\Modules\Notifications\Support;

use App\Modules\Notifications\Contracts\StaffPush;
use App\Modules\Notifications\Data\StaffPushMessage;
use Psr\Log\LoggerInterface;

/**
 * Заглушка push до FCM (задача 1.4.6): у журнал — лише вид, тенант, користувач і id запису стрічки, без тексту (у текстах
 * інших видів буде ім'я клієнта).
 */
final readonly class LogStaffPush implements StaffPush
{
    public function __construct(private LoggerInterface $log) {}

    public function send(StaffPushMessage $message): void
    {
        $this->log->info('Staff push is not configured (FCM — task 1.4.6): notification kept in the feed only.', [
            'type' => $message->type->value,
            'tenant_id' => $message->tenantId,
            'user_id' => $message->userId,
            'notification_id' => $message->notificationId,
        ]);
    }
}
