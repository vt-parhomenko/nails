<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Clients\Data\ResolvedIdentity;
use App\Modules\Messaging\Data\InboundEvent;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\InboundEventType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Розмова ідентичності й вхідні повідомлення в її стрічці (арх. 4.7, 13.1, кроки 3–4 ProcessInboundEvent).
 *
 * - Розмова — одна на ідентичність (UNIQUE): створюється з першим повідомленням, client_id — клієнт ідентичності
 *   (далі його веде тригер БД).
 * - Повідомлення дедуплікуються за зовнішнім id у розмові: повтор не додає рядка й не рахує непрочитане вдруге.
 * - /start зберігається як «/start» без параметра (у параметрі — одноразовий токен deep link), контакт — нормалізованим
 *   номером у payload, голосові й вкладення — описом без вмісту файлу.
 */
final class ConversationFeed
{
    private const int MAX_TEXT = 10000;

    public function conversationFor(Connection $db, string $tenantId, ChannelKind $channel, ?string $accountId, ResolvedIdentity $identity): string
    {
        $row = $db->selectOne(<<<'SQL'
            insert into conversations (id, tenant_id, channel, channel_account_id, channel_identity_id, client_id, created_at, updated_at)
            values (?, ?, ?, ?, ?, ?, now(), now())
            on conflict (tenant_id, channel_identity_id) do update set updated_at = conversations.updated_at
            returning id
            SQL, [(string) Str::uuid7(), $tenantId, $channel->value, $accountId, $identity->identityId, $identity->clientId]);

        return (string) $row->id;
    }

    /**
     * @return string|null id нового повідомлення; null — таке вже є (повтор)
     */
    public function appendInbound(Connection $db, string $tenantId, string $conversationId, InboundEvent $event): ?string
    {
        [$body, $payload] = match ($event->type) {
            InboundEventType::Start => ['/start', []],
            InboundEventType::Contact => [null, ['contact' => $event->contact === null ? null : [
                'phone' => InboundPhone::e164($event->contact->phone),
                'own' => $event->contact->own,
            ]]],
            default => [
                $event->text === null || $event->text === '' ? null : mb_substr($event->text, 0, self::MAX_TEXT),
                $event->attachments === [] ? [] : ['attachments' => $event->attachments],
            ],
        };

        $row = $db->selectOne(<<<'SQL'
            insert into messages (id, tenant_id, conversation_id, direction, author_type, body, payload, external_message_id, created_at)
            values (?, ?, ?, 'in', 'client', ?, ?::jsonb, ?, ?)
            on conflict (tenant_id, conversation_id, external_message_id) where direction = 'in' do nothing
            returning id
            SQL, [
            (string) Str::uuid7(), $tenantId, $conversationId, $body,
            json_encode((object) $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $event->externalMessageId, self::moment($event->occurredAt),
        ]);

        if (! is_object($row) || ! is_string($row->id ?? null)) {
            return null;
        }

        $db->update(<<<'SQL'
            update conversations
               set last_message_at = greatest(coalesce(last_message_at, ?::timestamptz), ?::timestamptz),
                   last_inbound_at = greatest(coalesce(last_inbound_at, ?::timestamptz), ?::timestamptz),
                   unread_for_staff = unread_for_staff + 1,
                   updated_at = now()
             where tenant_id = ? and id = ?
            SQL, array_merge(array_fill(0, 4, self::moment($event->occurredAt)), [$tenantId, $conversationId]));

        return $row->id;
    }

    private static function moment(CarbonImmutable $moment): string
    {
        return $moment->utc()->format('Y-m-d H:i:s.uP');
    }
}
