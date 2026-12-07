<?php

namespace App\Modules\Messaging\Support;

use Illuminate\Database\Connection;
use stdClass;

/**
 * Рядок розмови під FOR UPDATE для змін (задача 2.1.3): відповідь майстра, режим AI, прочитано, маршрутизація вхідного
 * повідомлення — по одній зміні розмови за раз. resume_due — чи минула тиша AI (ai_resume_at ≤ now() бази: той самий
 * годинник, що пише ai_resume_at).
 */
final class ConversationRows
{
    public static function lock(Connection $db, string $tenantId, string $conversationId): ?stdClass
    {
        $row = $db->selectOne(<<<'SQL'
            select id, channel, channel_account_id, channel_identity_id, client_id, ai_state, ai_resume_at, pin_human,
                   handoff_reason, needs_attention, unread_for_staff, version,
                   (ai_resume_at is not null and ai_resume_at <= now()) as resume_due
              from conversations
             where tenant_id = ? and id = ?
               for update
            SQL, [$tenantId, $conversationId]);

        return $row instanceof stdClass ? $row : null;
    }

    public static function accountStatus(Connection $db, ?string $accountId): ?string
    {
        if ($accountId === null) {
            return null;
        }

        $status = $db->table('channel_accounts')->where('id', $accountId)->value('status');

        return is_string($status) ? $status : null;
    }
}
