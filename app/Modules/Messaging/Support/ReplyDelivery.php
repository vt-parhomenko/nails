<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Contracts\ChannelDriver;
use App\Modules\Messaging\Data\OutgoingMessage;
use App\Modules\Messaging\Data\ReplyChannel;
use App\Modules\Messaging\Data\SendResult;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\MessagePurpose;
use App\Modules\Messaging\Enums\SendStatus;
use App\Modules\Messaging\Events\ConversationChanged;
use App\Modules\Messaging\Jobs\DeliverConversationMessage;
use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Доставка відповіді майстра (задача 2.1.3, арх. 8.6.4, 9.1–9.2): лише каналом розмови, простим текстом із префіксом
 * «{Ім'я} (майстер):» — клієнтка бачить, що пише людина, а не AI-помічник того самого бота.
 *
 * 1. Коротка транзакція: повідомлення ще pending, канал і далі доступний (бота не відключено, клієнтка не заблокувала
 *    бота), інакше — failed з причиною без виклику каналу.
 * 2. Виклик драйвера поза транзакцією (ключ ідемпотентності — id повідомлення).
 * 3. Коротка транзакція: sent з id повідомлення в каналі; blocked — failed bot_blocked; retry_later — нова задача
 *    з затримкою (до MAX_ATTEMPTS, далі failed send_retry_exhausted); помилка — failed з кодом драйвера.
 *
 * Кожна зміна статусу — realtime conversation.message (застосунок оновлює галочку доставки).
 */
final readonly class ReplyDelivery
{
    public const int MAX_ATTEMPTS = 3;

    public const int DEFAULT_RETRY_SECONDS = 30;

    public const string ERROR_SEND_FAILED = 'send_failed';

    public const string ERROR_RETRY_EXHAUSTED = 'send_retry_exhausted';

    public const string ERROR_INTERRUPTED = 'send_interrupted';

    public function __construct(
        private TenantDb $tenantDb,
        private ChannelDrivers $drivers,
        private ReplyChannels $channels,
        private ChannelIdentities $identities,
        private TenantDirectory $tenants,
        private ConversationAccess $access,
        private Dispatcher $events,
        private Bus $bus,
    ) {}

    public function deliver(string $tenantId, string $messageId, int $attempt): void
    {
        $target = $this->tenantDb->run($tenantId, fn (Connection $db): ?array => $this->prepare($db, $tenantId, $messageId));

        if ($target === null) {
            return;
        }

        [$driver, $message, $identity] = $target;

        try {
            $result = $driver->send($message, $identity);
        } catch (Throwable $e) {
            // Драйвер мав перетворити мережеві збої на retry_later; непередбачений виняток — у звіт, повідомлення — failed.
            report($e);
            $result = new SendResult(SendStatus::Failed, errorCode: self::ERROR_SEND_FAILED);
        }

        if ($result->status === SendStatus::RetryLater && $attempt < self::MAX_ATTEMPTS) {
            $this->bus->dispatch((new DeliverConversationMessage($tenantId, $messageId, $attempt + 1))
                ->delay(max(1, $result->retryAfterSeconds ?? self::DEFAULT_RETRY_SECONDS)));

            return;
        }

        $this->tenantDb->run($tenantId, fn (Connection $db) => match ($result->status) {
            SendStatus::Sent => $this->finish($db, $tenantId, $messageId, 'sent', null, $result->externalMessageId),
            SendStatus::Blocked => $this->finish($db, $tenantId, $messageId, 'failed', 'bot_blocked'),
            SendStatus::RetryLater => $this->finish($db, $tenantId, $messageId, 'failed', self::ERROR_RETRY_EXHAUSTED),
            SendStatus::Failed => $this->finish($db, $tenantId, $messageId, 'failed', self::errorCode($result->errorCode)),
        });
    }

    /** Задачу зупинено (таймаут, падіння воркера): повідомлення, що досі pending, — недоставлене. */
    public function abandon(string $tenantId, string $messageId): void
    {
        $this->tenantDb->run($tenantId, fn (Connection $db) => $this->finish($db, $tenantId, $messageId, 'failed', self::ERROR_INTERRUPTED));
    }

    /**
     * @return array{ChannelDriver, OutgoingMessage, ChannelIdentityView}|null
     */
    private function prepare(Connection $db, string $tenantId, string $messageId): ?array
    {
        $row = $db->selectOne(<<<'SQL'
            select m.body, m.payload, m.delivery_status, m.direction, m.author_type,
                   c.channel, c.channel_account_id, c.channel_identity_id
              from messages m
              join conversations c on c.tenant_id = m.tenant_id and c.id = m.conversation_id
             where m.tenant_id = ? and m.id = ?
               for update of m
            SQL, [$tenantId, $messageId]);

        if ($row === null || $row->direction !== 'out' || $row->delivery_status !== 'pending' || ! is_string($row->body)) {
            return null;
        }

        $channel = ChannelKind::from((string) $row->channel);
        $identity = $this->identities->find((string) $row->channel_identity_id);
        $account = ConversationRows::accountStatus($db, is_string($row->channel_account_id) ? $row->channel_account_id : null);
        $check = $this->channels->check($channel, $channel, $account === null ? null : ChannelAccountStatus::from($account), $identity);
        $driver = $this->drivers->for($channel);

        if (! $check->available || $driver === null || $identity === null) {
            $this->finish($db, $tenantId, $messageId, 'failed', $check->reason ?? ReplyChannel::REASON_NOT_CONNECTED);

            return null;
        }

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $row->payload, true) ?: [];
        $staffId = is_string($payload['staff_id'] ?? null) ? $payload['staff_id'] : null;
        $name = $staffId === null ? null : $this->tenants->staffMember($staffId)?->displayName;
        $prefix = (string) ($name === null ? __('conversations.staff_prefix_unnamed') : __('conversations.staff_prefix', ['name' => $name]));

        return [$driver, new OutgoingMessage($messageId, MessagePurpose::Reply, $prefix.' '.$row->body), $identity];
    }

    private function finish(Connection $db, string $tenantId, string $messageId, string $status, ?string $error, ?string $externalId = null): void
    {
        $conversation = $db->table('messages')->where('tenant_id', $tenantId)->where('id', $messageId)->where('delivery_status', 'pending')->value('conversation_id');

        if (! is_string($conversation)) {
            return;
        }

        $db->table('messages')->where('tenant_id', $tenantId)->where('id', $messageId)->update([
            'delivery_status' => $status,
            'error' => $error,
            'external_message_id' => $externalId === null ? null : mb_substr($externalId, 0, 200),
        ]);

        $clientId = $db->table('conversations')->where('tenant_id', $tenantId)->where('id', $conversation)->value('client_id');
        $this->events->dispatch(new ConversationChanged($tenantId, $conversation, $this->access->staffIds($tenantId, is_string($clientId) ? $clientId : null)));
    }

    /** Код помилки драйвера для messages.error (CHECK ^[a-z0-9_]{1,40}$), інакше загальний. */
    private static function errorCode(?string $code): string
    {
        return $code !== null && preg_match('/^[a-z0-9_]{1,40}$/', $code) === 1 ? $code : self::ERROR_SEND_FAILED;
    }
}
