<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Clients\Actions\ResolveChannelIdentity;
use App\Modules\Clients\Data\InboundIdentity;
use App\Modules\Clients\Data\PhoneClaim;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use App\Modules\Messaging\Data\InboundEvent;
use App\Modules\Messaging\Data\StoredInboundEvent;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\InboundEventType;
use App\Modules\Messaging\Enums\InboundSource;
use App\Modules\Messaging\Events\MessageReceived;
use App\Modules\Messaging\Exceptions\InvalidInboundPayload;
use App\Modules\Messaging\Support\ChannelDrivers;
use App\Modules\Messaging\Support\ConversationFeed;
use App\Modules\Messaging\Support\InboundPhone;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;

/**
 * Обробка однієї вхідної події (ProcessInboundEvent, арх. 13.1; задача 2.1.1) у транзакції тенанта:
 *
 * 1. Рядок inbound_events — під FOR UPDATE; уже оброблену подію (повтор задачі) пропускаємо.
 * 2. Драйвер каналу розбирає подію (parseInbound). Немає драйвера — помилка driver_missing, не той формат —
 *    invalid_payload; обидві без повторів.
 * 3. Для кожної події — ідентичність і склейка за телефоном (Clients\Actions\ResolveChannelIdentity: свій контакт
 *    Telegram — підтверджений номер, чужий — нічого), а повідомлення клієнта (текст, голосове, контакт, /start) —
 *    у стрічку розмови з дедуплікацією й лічильником непрочитаного; після коміту — MessageReceived.
 * 4. processed_at і чия це подія (channel_identity_id: client:erase знаходить сирі події клієнта).
 *
 * Маршрутизація (чорний список, обмеження AI, human_active, охоронець і клієнтський агент), Mercure і push — задачі
 * 2.1.3, 2.5, 2.6 через MessageReceived; статуси доставки (Delivery) — outbox, 2.2.2.
 */
final readonly class HandleInboundEvent
{
    public const string ERROR_DRIVER_MISSING = 'driver_missing';

    public const string ERROR_INVALID_PAYLOAD = 'invalid_payload';

    public function __construct(
        private ChannelDrivers $drivers,
        private ResolveChannelIdentity $identities,
        private ConversationFeed $feed,
        private Dispatcher $events,
    ) {}

    public function handle(Connection $db, string $tenantId, string $inboundEventId, CarbonImmutable $now): void
    {
        $row = $db->table('inbound_events')->where('tenant_id', $tenantId)->where('id', $inboundEventId)->lockForUpdate()->first();

        if ($row === null || $row->processed_at !== null) {
            return;
        }

        $source = InboundSource::from((string) $row->source);
        $channel = $source->channel();
        $driver = $this->drivers->for($channel);

        if ($driver === null) {
            $this->finish($db, $tenantId, $inboundEventId, $now, self::ERROR_DRIVER_MISSING, null);

            return;
        }

        try {
            /** @var array<string, mixed> $payload */
            $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);
            $events = $driver->parseInbound(new StoredInboundEvent(
                id: $inboundEventId,
                tenantId: $tenantId,
                source: $source,
                channelAccountId: $row->channel_account_id,
                externalEventId: (string) $row->external_event_id,
                type: (string) $row->type,
                payload: $payload,
                receivedAt: CarbonImmutable::parse((string) $row->received_at),
            ));
        } catch (InvalidInboundPayload) {
            $this->finish($db, $tenantId, $inboundEventId, $now, self::ERROR_INVALID_PAYLOAD, null);

            return;
        }

        $identityId = null;

        foreach ($events as $event) {
            if ($event->type === InboundEventType::Delivery) {
                continue;
            }

            $identity = $this->identities->handle($db, $tenantId, self::identity($channel, $row->channel_account_id, $event));
            $identityId ??= $identity->identityId;

            if (! $event->type->addsMessage()) {
                continue;
            }

            $conversationId = $this->feed->conversationFor($db, $tenantId, $channel, $row->channel_account_id, $identity);
            $messageId = $this->feed->appendInbound($db, $tenantId, $conversationId, $event);

            if ($messageId !== null) {
                $this->events->dispatch(new MessageReceived($tenantId, $conversationId, $messageId, $identity->identityId, $identity->clientId));
            }
        }

        $this->finish($db, $tenantId, $inboundEventId, $now, null, $identityId);
    }

    private function finish(Connection $db, string $tenantId, string $inboundEventId, CarbonImmutable $now, ?string $error, ?string $identityId): void
    {
        $db->table('inbound_events')->where('tenant_id', $tenantId)->where('id', $inboundEventId)->update([
            'processed_at' => $now,
            'error' => $error,
            'channel_identity_id' => $identityId,
        ]);
    }

    private static function identity(ChannelKind $channel, ?string $accountId, InboundEvent $event): InboundIdentity
    {
        $phone = null;

        if ($event->type === InboundEventType::Contact && $event->contact !== null) {
            $e164 = InboundPhone::e164($event->contact->phone);
            // Підтверджений лише свій контакт Telegram (contact.user_id == from.id, арх. 4.5); чужий контакт — не номер
            // цієї людини, тож нічого не змінює.
            $phone = $e164 === null || ! $event->contact->own ? null : new PhoneClaim(
                $e164,
                $channel === ChannelKind::Telegram ? IdentityPhoneSource::TelegramContact : IdentityPhoneSource::Typed,
                verified: $channel === ChannelKind::Telegram,
            );
        }

        return new InboundIdentity(
            channel: $channel->identityChannel(),
            channelAccountId: $accountId,
            externalUserId: $event->sender->externalUserId,
            profile: $event->sender->profile,
            at: $event->occurredAt,
            inbound: $event->type->opensChat(),
            started: $event->type === InboundEventType::Start,
            writeAccess: $event->type === InboundEventType::WriteAccess,
            blocked: $event->type === InboundEventType::Blocked,
            unblocked: $event->type === InboundEventType::Unblocked,
            phone: $phone,
        );
    }
}
