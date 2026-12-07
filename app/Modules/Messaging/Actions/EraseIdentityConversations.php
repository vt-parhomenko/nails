<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Notifications\Actions\ForgetConversationNotifications;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Знеособлення розмов ідентичностей клієнта для client:erase (арх. 9.6, 15.2; задача 2.1.1) — до того, як EraseClient
 * відв'яже й зітре самі ідентичності:
 * - повідомлення розмов: текст, вкладення й контакт (payload), розшифровка голосового й помилка — прибираються;
 *   рядки, напрям, автор і час лишаються (стрічка «було N повідомлень»);
 * - сирі вхідні події цих ідентичностей (inbound_events, 30 днів): payload → {};
 * - сповіщення майстру про ці розмови (inbox.attention з ім'ям клієнтки, задача 2.1.3) — нейтральний текст;
 * - збережені відповіді для повторів за Idempotency-Key (відповідь майстра в розмові містить текст листування).
 * Розмова лишається без клієнта (client_id веде тригер ідентичності).
 */
final readonly class EraseIdentityConversations
{
    public function __construct(private ForgetConversationNotifications $notifications) {}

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

        /** @var list<string> $conversations */
        $conversations = array_map(static fn (stdClass $row): string => (string) $row->id, $db->select(
            'select id from conversations where tenant_id = ? and channel_identity_id = any(?::uuid[]) order by id',
            [$tenantId, $ids],
        ));

        if ($conversations !== []) {
            $this->notifications->handle($db, $tenantId, $conversations);
            $db->delete(
                'delete from idempotency_keys where tenant_id = ? and scope = ? and response_body::text like any (?::text[])',
                [$tenantId, SendStaffReply::IDEMPOTENCY_SCOPE, '{'.implode(',', array_map(static fn (string $id): string => '"%'.$id.'%"', $conversations)).'}'],
            );
        }

        return $messages;
    }
}
