<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Notifications\Contracts\StaffPush;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Data\StaffPushMessage;
use App\Modules\Notifications\Events\StaffNotificationCreated;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Сповіщення учасникам тенанта (арх. 9.3): запис у стрічці staff_notifications кожному з користувачів і після коміту —
 * realtime notification.created у топік користувача (StaffNotificationCreated) і push, якщо його ввімкнено прапорцем
 * notifications.push.enabled (STAFF_PUSH_ENABLED; до FCM, задача 1.4.6, вимкнено — сповіщення доходить стрічкою й
 * realtime). Повтор із тим самим dedupe_key нічого не додає й нічого не шле. Кому адресувати, вирішує викликач (власниці
 * — NotifyTenantOwners, учасники, що бачать розмову, — скринька, задача 2.1.3).
 */
final readonly class NotifyStaffMembers
{
    public function __construct(
        private StaffPush $push,
        private Dispatcher $events,
        private Repository $config,
    ) {}

    /**
     * @param  list<string>  $userIds
     * @return int скільки записів стрічки додано
     */
    public function handle(Connection $db, string $tenantId, array $userIds, StaffNotice $notice): int
    {
        $sent = 0;
        $push = (bool) $this->config->get('notifications.push.enabled', false);

        foreach (array_values(array_unique($userIds)) as $userId) {
            $id = (string) Str::uuid7();

            $inserted = $db->table('staff_notifications')->insertOrIgnore([
                'id' => $id,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'type' => $notice->type->value,
                'title' => $notice->title,
                'body' => $notice->body,
                'data' => json_encode((object) $notice->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'dedupe_key' => $notice->dedupeKey,
                'created_at' => $db->raw('now()'),
            ]);

            if ($inserted !== 1) {
                continue;
            }

            $sent++;
            $this->events->dispatch(new StaffNotificationCreated($tenantId, $userId, $id, $notice->type));

            if ($push) {
                $message = new StaffPushMessage($tenantId, $userId, $id, $notice->type, $notice->title, $notice->body, $notice->data);
                $db->afterCommit(fn () => $this->push->send($message));
            }
        }

        return $sent;
    }
}
