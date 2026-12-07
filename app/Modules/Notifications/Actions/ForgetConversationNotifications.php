<?php

namespace App\Modules\Notifications\Actions;

use Illuminate\Database\Connection;

/**
 * Знеособлення сповіщень про розмови для client:erase (арх. 9.6, 15.2; задача 2.1.3): у стрічці майстра inbox.attention
 * несе ім'я клієнтки в заголовку й тексті. Для розмов стертих ідентичностей текст замінюється нейтральним; вид, id
 * розмови й час лишаються.
 */
final class ForgetConversationNotifications
{
    /**
     * @param  list<string>  $conversationIds
     * @return int змінених сповіщень
     */
    public function handle(Connection $db, string $tenantId, array $conversationIds): int
    {
        if ($conversationIds === []) {
            return 0;
        }

        $title = (string) __('notifications.erased.title');
        $body = (string) __('notifications.erased.body');

        return $db->update(<<<'SQL'
            update staff_notifications set title = ?, body = ?
             where tenant_id = ? and data->>'conversation_id' = any(?::text[])
               and (title <> ? or body <> ?)
            SQL, [$title, $body, $tenantId, '{'.implode(',', $conversationIds).'}', $title, $body]);
    }
}
