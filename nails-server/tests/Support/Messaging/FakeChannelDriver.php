<?php

namespace Tests\Support\Messaging;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Contracts\ChannelDriver;
use App\Modules\Messaging\Data\ChannelCapabilities;
use App\Modules\Messaging\Data\Eligibility;
use App\Modules\Messaging\Data\InboundContact;
use App\Modules\Messaging\Data\InboundEnvelope;
use App\Modules\Messaging\Data\InboundEvent;
use App\Modules\Messaging\Data\InboundSender;
use App\Modules\Messaging\Data\OutgoingMessage;
use App\Modules\Messaging\Data\SendResult;
use App\Modules\Messaging\Data\StoredInboundEvent;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\CostModel;
use App\Modules\Messaging\Enums\InboundEventType;
use App\Modules\Messaging\Enums\MessagePurpose;
use App\Modules\Messaging\Exceptions\InvalidInboundPayload;
use App\Modules\Messaging\Exceptions\WebhookRejected;
use App\Platform\Tenancy\ResolvedChannelAccount;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Фейковий драйвер каналу для тестів конвеєра (задача 2.1.1): справжніх каналів ще немає, а TelegramDriver — задача
 * 2.3.3. Реєструється як драйвер telegram (config/channels.php drivers) і розуміє підмножину формату Bot API — ті самі
 * JSON-фікстури (tests/Support/Messaging/fixtures/telegram) візьме 2.3.3:
 *
 * - справжність — заголовок X-Telegram-Bot-Api-Secret-Token, SHA-256 якого має збігтися з webhook_secret_hash акаунта;
 * - одна подія на запит з update_id (дедуплікація);
 * - message (текст, /start з параметром, contact, voice, write_access_allowed), callback_query, my_chat_member
 *   (kicked — заблокував бота, member — розблокував); решта — без подій.
 *
 * Відправка нічого не надсилає: записує повідомлення в SentMessages (з контейнера) і повертає його сценарій — за
 * замовчуванням «надіслано» з id fake-<ключ ідемпотентності>.
 */
final class FakeChannelDriver implements ChannelDriver
{
    public function __construct(private readonly SentMessages $sent) {}

    public const string SECRET_HEADER = 'X-Telegram-Bot-Api-Secret-Token';

    /** Типи оновлень Bot API, які розбирає фейк (inbound_events.type). */
    private const array UPDATE_TYPES = ['message', 'edited_message', 'callback_query', 'my_chat_member'];

    public function kind(): ChannelKind
    {
        return ChannelKind::Telegram;
    }

    public function capabilities(): ChannelCapabilities
    {
        return new ChannelCapabilities(canInitiate: true, sessionWindowHours: null, maxText: 4096, buttons: true, webAppButton: true,
            voiceIn: true, costModel: CostModel::Free);
    }

    public function verifyWebhook(Request $request, ?ResolvedChannelAccount $account): void
    {
        $secret = $request->header(self::SECRET_HEADER);

        if (! is_string($secret) || $secret === '' || $account?->webhookSecretHash === null
            || ! hash_equals($account->webhookSecretHash, hash('sha256', $secret))) {
            throw new WebhookRejected('The webhook secret does not match.');
        }
    }

    public function envelopes(Request $request, ?ResolvedChannelAccount $account): array
    {
        $update = $request->json()->all();

        if (! is_int($update['update_id'] ?? null)) {
            throw new InvalidInboundPayload('An update without update_id.');
        }

        $type = 'unknown';

        foreach (self::UPDATE_TYPES as $candidate) {
            if (array_key_exists($candidate, $update)) {
                $type = $candidate;
                break;
            }
        }

        return [new InboundEnvelope((string) $update['update_id'], $type, $update)];
    }

    public function parseInbound(StoredInboundEvent $event): array
    {
        $update = $event->payload;

        return match ($event->type) {
            'message' => [self::message(self::object($update['message'] ?? null))],
            'callback_query' => [self::callback(self::object($update['callback_query'] ?? null))],
            'my_chat_member' => [self::chatMember(self::object($update['my_chat_member'] ?? null))],
            default => [],
        };
    }

    public function eligibility(ChannelIdentityView $to, MessagePurpose $purpose): Eligibility
    {
        if ($to->blockedBotAt !== null) {
            return Eligibility::no('bot_blocked');
        }

        return $to->canMessage ? Eligibility::yes() : Eligibility::no('not_started');
    }

    public function send(OutgoingMessage $message, ChannelIdentityView $to): SendResult
    {
        return $this->sent->record($message, $to);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private static function message(array $message): InboundEvent
    {
        $from = self::sender($message);
        $at = self::date($message);
        $id = isset($message['message_id']) ? (string) $message['message_id'] : null;
        $text = is_string($message['text'] ?? null) ? $message['text'] : null;

        if (isset($message['contact']) && is_array($message['contact'])) {
            $contact = $message['contact'];

            return new InboundEvent(InboundEventType::Contact, $from, $at, $id, contact: new InboundContact(
                (string) ($contact['phone_number'] ?? ''),
                own: isset($contact['user_id']) && (string) $contact['user_id'] === $from->externalUserId,
            ));
        }

        if (isset($message['write_access_allowed'])) {
            return new InboundEvent(InboundEventType::WriteAccess, $from, $at, $id);
        }

        if ($text !== null && preg_match('/^\/start(?:\s+(\S+))?$/', $text, $start) === 1) {
            return new InboundEvent(InboundEventType::Start, $from, $at, $id, startParam: $start[1] ?? null);
        }

        $attachments = [];

        if (isset($message['voice']) && is_array($message['voice'])) {
            $attachments[] = [
                'kind' => 'voice',
                'duration_s' => (int) ($message['voice']['duration'] ?? 0),
                'file_id' => (string) ($message['voice']['file_id'] ?? ''),
                'mime' => (string) ($message['voice']['mime_type'] ?? 'audio/ogg'),
            ];
        }

        return new InboundEvent(InboundEventType::Message, $from, $at, $id, $text, $attachments);
    }

    /**
     * @param  array<string, mixed>  $callback
     */
    private static function callback(array $callback): InboundEvent
    {
        return new InboundEvent(InboundEventType::Callback, self::sender($callback), CarbonImmutable::now(),
            callbackData: is_string($callback['data'] ?? null) ? $callback['data'] : null);
    }

    /**
     * @param  array<string, mixed>  $member
     */
    private static function chatMember(array $member): InboundEvent
    {
        $status = self::object($member['new_chat_member'] ?? null)['status'] ?? null;

        return new InboundEvent($status === 'kicked' ? InboundEventType::Blocked : InboundEventType::Unblocked, self::sender($member), self::date($member));
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private static function sender(array $object): InboundSender
    {
        $from = self::object($object['from'] ?? null);

        if (! isset($from['id'])) {
            throw new InvalidInboundPayload('An update without from.id.');
        }

        $profile = [];

        foreach (['first_name', 'last_name', 'username', 'language_code'] as $field) {
            if (is_string($from[$field] ?? null)) {
                $profile[$field] = $from[$field];
            }
        }

        return new InboundSender((string) $from['id'], $profile);
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private static function date(array $object): CarbonImmutable
    {
        return is_int($object['date'] ?? null) ? CarbonImmutable::createFromTimestampUTC($object['date']) : CarbonImmutable::now();
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidInboundPayload('An update of an unexpected shape.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
