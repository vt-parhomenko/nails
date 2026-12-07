<?php

namespace App\Modules\Notifications\Actions;

use App\Modules\Identity\Contracts\MemberDirectory;
use App\Modules\Notifications\Contracts\StaffPush;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Data\StaffPushMessage;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Сповіщення власниці тенанта (соло-майстер і є власницею; у студії — власниці, арх. 9.3, 9.5): запис у стрічці
 * staff_notifications кожній активній власниці й push після коміту транзакції. Повтор із тим самим dedupe_key
 * нічого не додає й push не шле.
 *
 * @return int скільки записів стрічки додано
 */
final readonly class NotifyTenantOwners
{
    public function __construct(private MemberDirectory $members, private StaffPush $push) {}

    public function handle(Connection $db, string $tenantId, StaffNotice $notice): int
    {
        $sent = 0;

        foreach ($this->members->activeOwnerUserIds($tenantId) as $userId) {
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

            if ($inserted === 1) {
                $sent++;
                $message = new StaffPushMessage($tenantId, $userId, $id, $notice->type, $notice->title, $notice->body, $notice->data);
                $db->afterCommit(fn () => $this->push->send($message));
            }
        }

        return $sent;
    }
}
