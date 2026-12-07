<?php

namespace App\Modules\Messaging\Actions;

use Illuminate\Database\Connection;

/**
 * Знеособлення розмов ідентичностей клієнта для client:erase (арх. 9.6, 15.2; задача 2.1.1) — до того, як EraseClient
 * відв'яже й зітре самі ідентичності:
 * - повідомлення розмов: текст, вкладення й контакт (payload), розшифровка голосового й помилка — прибираються;
 *   рядки, напрям, автор і час лишаються (стрічка «було N повідомлень»);
 * - сирі вхідні події цих ідентичностей (inbound_events, 30 днів): payload → {}.
 * Розмова лишається без клієнта (client_id веде тригер ідентичності).
 */
final class EraseIdentityConversations
{
    /**
     * @param  list<string>  $identityIds
     * @return int знеособлених повідомлень
     */
    public function handle(Connection $db, string $tenantId, array $identityIds): int
    {
        if ($identityIds === []) {
            return 0;
        }

        $ids = '{'.implode(',', $identityIds).'}';

        $messages = $db->update(<<<'SQL'
            update messages m
               set body = null, payload = '{}'::jsonb, transcript = null, error = null
              from conversations c
             where c.tenant_id = ? and c.channel_identity_id = any(?::uuid[])
               and m.tenant_id = c.tenant_id and m.conversation_id = c.id
               and (m.body is not null or m.payload <> '{}'::jsonb or m.transcript is not null or m.error is not null)
            SQL, [$tenantId, $ids]);

        $db->update(<<<'SQL'
            update inbound_events set payload = '{}'::jsonb
             where tenant_id = ? and channel_identity_id = any(?::uuid[]) and payload <> '{}'::jsonb
            SQL, [$tenantId, $ids]);

        return $messages;
    }
}
