<?php

namespace App\Modules\Messaging\Support;

use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Identity\Data\Member;
use App\Modules\Messaging\Data\ConversationFilter;
use App\Modules\Messaging\Data\ConversationView;
use App\Modules\Messaging\Data\InboxSummary;
use App\Modules\Messaging\Data\MessageView;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Modules\Messaging\Enums\MessageAuthor;
use App\Modules\Messaging\Enums\MessageDeliveryStatus;
use App\Modules\Messaging\Enums\MessageDirection;
use App\Modules\Messaging\Enums\MessageKind;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use LogicException;
use stdClass;

/**
 * Скринька розмов для API майстра (задача 2.1.3, арх. 4.7, 5.6, 7.4) у транзакції тенанта запиту: RLS показує лише
 * розмови тенанта, видимість у студії — ConversationAccess.
 *
 * У списку лише розмови з повідомленнями, від найсвіжішої (last_message_at, id). Стрічка розмови — від найновішого
 * повідомлення (created_at, id; індекс messages_feed). Сторінки курсорні: елементи сторінки — сирі рядки (курсор
 * бере з них момент із мікросекундами), подання будується окремо (views()/messageViews()).
 */
final readonly class ConversationViews
{
    private const array COLUMNS = [
        'id', 'channel', 'channel_account_id', 'channel_identity_id', 'client_id', 'ai_state', 'ai_resume_at', 'pin_human',
        'handoff_reason', 'needs_attention', 'last_message_at', 'last_inbound_at', 'last_staff_reply_at', 'unread_for_staff', 'version',
    ];

    private const array MESSAGE_COLUMNS = [
        'id', 'conversation_id', 'direction', 'author_type', 'author_user_id', 'body', 'payload', 'transcript',
        'delivery_status', 'error', 'created_at',
    ];

    /** Найдовший текст останнього повідомлення в списку розмов. */
    private const int PREVIEW_LENGTH = 200;

    public function __construct(
        private ConversationAccess $access,
        private ReplyChannels $replyChannels,
        private ChannelIdentities $identities,
        private ClientDirectory $clients,
        private TenantDirectory $tenants,
    ) {}

    /**
     * Сторінка скриньки: сирі рядки conversations (для курсора); подання — views().
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function page(Connection $db, Member $member, ConversationFilter $filter): CursorPaginator
    {
        $query = $db->table('conversations')
            ->select(self::COLUMNS)
            ->whereNotNull('last_message_at')
            ->when($filter->attentionOnly, fn ($q) => $q->where('needs_attention', true))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');
        $this->access->constrain($query, $member, $filter->staffId);

        $page = $query->cursorPaginate($filter->perPage, ['*'], 'cursor', $filter->cursor);

        if (! $page instanceof CursorPaginator) {
            throw new LogicException('The query builder returned an unexpected cursor paginator.');
        }

        /** @var CursorPaginator<int, stdClass> $page */
        return $page;
    }

    /**
     * Розмова, яку учасник бачить, або null (чужа, невидима майстру студії, неіснуюча).
     */
    public function find(Connection $db, Member $member, string $conversationId): ?ConversationView
    {
        $row = $this->row($db, $conversationId);

        if ($row === null || ! $this->visible($member, $row)) {
            return null;
        }

        return $this->views($db, $member, [$row])[$row->id] ?? null;
    }

    /** Чи бачить учасник розмову цього рядка (арх. 5.6). */
    public function visible(Member $member, stdClass $row): bool
    {
        return $this->access->canSee($member, self::nullable($row->client_id));
    }

    /** Рядок розмови тенанта без перевірки видимості (для Actions і перевірок у контролері). */
    public function row(Connection $db, string $conversationId): ?stdClass
    {
        $row = $db->table('conversations')->select(self::COLUMNS)->where('id', $conversationId)->first();

        return $row instanceof stdClass ? $row : null;
    }

    /**
     * Подання рядків розмов кількома запитами: ідентичності, клієнтки, чорний список, останні повідомлення, стан ботів.
     *
     * @param  list<stdClass>  $rows
     * @return array<string, ConversationView> за id розмови
     */
    public function views(Connection $db, Member $member, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $pluck = static fn (string $field): array => array_values(array_unique(array_filter(
            array_map(static fn (stdClass $row): ?string => self::nullable($row->{$field}), $rows),
            static fn (?string $value): bool => $value !== null,
        )));

        $identities = $this->identities->findMany($pluck('channel_identity_id'));
        $clientIds = $pluck('client_id');
        $clients = $this->clients->summaries($clientIds);
        $blocked = array_flip($this->clients->blockedIds($clientIds));
        $accounts = $this->accountStatuses($db, $pluck('channel_account_id'));
        $last = $this->lastMessages($db, $member, array_map(static fn (stdClass $row): string => (string) $row->id, $rows));
        $views = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;
            $channel = ChannelKind::from((string) $row->channel);
            $identity = $identities[(string) $row->channel_identity_id] ?? null;
            $clientId = self::nullable($row->client_id);
            $client = $clientId === null ? null : ($clients[$clientId] ?? null);
            $accountId = self::nullable($row->channel_account_id);

            $views[$id] = new ConversationView(
                id: $id,
                channel: $channel,
                displayName: self::displayName($client?->displayName, $identity),
                clientId: $client?->id,
                clientName: $client?->displayName,
                clientBlocked: $clientId !== null && isset($blocked[$clientId]),
                identity: $identity,
                aiState: ConversationAiState::from((string) $row->ai_state),
                aiResumeAt: self::moment($row->ai_resume_at),
                pinHuman: (bool) $row->pin_human,
                needsAttention: (bool) $row->needs_attention,
                handoffReason: self::nullable($row->handoff_reason),
                unread: (int) $row->unread_for_staff,
                lastMessage: $last[$id] ?? null,
                lastMessageAt: self::moment($row->last_message_at),
                lastInboundAt: self::moment($row->last_inbound_at),
                lastStaffReplyAt: self::moment($row->last_staff_reply_at),
                replyChannels: $this->replyChannels->options($channel, $accountId === null ? null : ($accounts[$accountId] ?? null), $identity),
                version: (int) $row->version,
            );
        }

        return $views;
    }

    /**
     * Лічильники скриньки для бейджа (з тією самою видимістю, що й список).
     */
    public function summary(Connection $db, Member $member): InboxSummary
    {
        $query = $db->table('conversations')
            ->selectRaw('count(*) filter (where needs_attention) as attention, count(*) filter (where unread_for_staff > 0) as unread')
            ->whereNotNull('last_message_at');
        $this->access->constrain($query, $member, null);
        $row = $query->first();

        return new InboxSummary((int) ($row->attention ?? 0), (int) ($row->unread ?? 0));
    }

    /**
     * Сторінка стрічки розмови від найновішого повідомлення: сирі рядки messages (для курсора); подання — messageViews().
     *
     * @return CursorPaginator<int, stdClass>
     */
    public function messagePage(Connection $db, string $conversationId, int $perPage, ?Cursor $cursor): CursorPaginator
    {
        $page = $db->table('messages')
            ->select(self::MESSAGE_COLUMNS)
            ->where('conversation_id', $conversationId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->cursorPaginate($perPage, ['*'], 'cursor', $cursor);

        if (! $page instanceof CursorPaginator) {
            throw new LogicException('The query builder returned an unexpected cursor paginator.');
        }

        /** @var CursorPaginator<int, stdClass> $page */
        return $page;
    }

    /** Одне повідомлення тенанта (відповідь на POST …/messages). */
    public function message(Connection $db, Member $member, string $messageId): ?MessageView
    {
        $row = $db->table('messages')->select(self::MESSAGE_COLUMNS)->where('id', $messageId)->first();

        return $row instanceof stdClass ? ($this->messageViews($member, [$row])[(string) $row->id] ?? null) : null;
    }

    /**
     * @param  list<stdClass>  $rows
     * @return array<string, MessageView> за id повідомлення
     */
    public function messageViews(Member $member, array $rows): array
    {
        $staffIds = [];
        $decoded = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $payload */
            $payload = is_string($row->payload) ? (json_decode($row->payload, true) ?: []) : [];
            $decoded[(string) $row->id] = $payload;

            if (is_string($payload['staff_id'] ?? null)) {
                $staffIds[] = $payload['staff_id'];
            }
        }

        $names = [];

        foreach (array_unique($staffIds) as $staffId) {
            $names[$staffId] = $this->tenants->staffMember($staffId)?->displayName;
        }

        $views = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;
            $payload = $decoded[$id];
            $author = MessageAuthor::from((string) $row->author_type);
            $staffId = $author === MessageAuthor::Staff && is_string($payload['staff_id'] ?? null) ? $payload['staff_id'] : null;
            $body = self::nullable($row->body);
            $attachments = self::attachments($payload);
            $contact = self::contact($payload);

            $views[$id] = new MessageView(
                id: $id,
                conversationId: (string) $row->conversation_id,
                direction: MessageDirection::from((string) $row->direction),
                author: $author,
                authorStaffId: $staffId,
                authorName: $staffId === null ? null : ($names[$staffId] ?? null),
                isMine: $author === MessageAuthor::Staff && self::nullable($row->author_user_id) === $member->userId,
                kind: self::kind($body, $attachments, $contact, $author),
                body: $body,
                transcript: self::nullable($row->transcript),
                attachments: $attachments,
                contact: $contact,
                deliveryStatus: $row->delivery_status === null ? null : MessageDeliveryStatus::from((string) $row->delivery_status),
                error: self::nullable($row->error),
                createdAt: CarbonImmutable::parse((string) $row->created_at),
            );
        }

        return $views;
    }

    /** Ім'я в скриньці й сповіщеннях: картка клієнтки, ім'я з профілю каналу, @username або «Без імені». */
    public static function displayName(?string $clientName, ?ChannelIdentityView $identity): string
    {
        $username = $identity?->username;

        return $clientName
            ?? $identity->displayName
            ?? ($username !== null ? '@'.$username : null)
            ?? (string) __('conversations.unnamed');
    }

    /**
     * Останнє повідомлення кожної розмови сторінки (текст скорочено).
     *
     * @param  list<string>  $conversationIds
     * @return array<string, MessageView>
     */
    private function lastMessages(Connection $db, Member $member, array $conversationIds): array
    {
        $rows = $db->select(
            'select distinct on (conversation_id) '.implode(', ', self::MESSAGE_COLUMNS).'
               from messages
              where conversation_id = any(?::uuid[])
              order by conversation_id, created_at desc, id desc',
            ['{'.implode(',', $conversationIds).'}'],
        );

        $result = [];

        foreach ($this->messageViews($member, array_values(array_filter($rows, static fn (mixed $row): bool => $row instanceof stdClass))) as $view) {
            $result[$view->conversationId] = $view->body === null || mb_strlen($view->body) <= self::PREVIEW_LENGTH ? $view : new MessageView(
                id: $view->id,
                conversationId: $view->conversationId,
                direction: $view->direction,
                author: $view->author,
                authorStaffId: $view->authorStaffId,
                authorName: $view->authorName,
                isMine: $view->isMine,
                kind: $view->kind,
                body: mb_substr($view->body, 0, self::PREVIEW_LENGTH - 1).'…',
                transcript: null,
                attachments: $view->attachments,
                contact: $view->contact,
                deliveryStatus: $view->deliveryStatus,
                error: $view->error,
                createdAt: $view->createdAt,
            );
        }

        return $result;
    }

    /**
     * @param  list<string>  $accountIds
     * @return array<string, ChannelAccountStatus>
     */
    private function accountStatuses(Connection $db, array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $result = [];

        foreach ($db->table('channel_accounts')->whereIn('id', $accountIds)->get(['id', 'status']) as $account) {
            $result[(string) $account->id] = ChannelAccountStatus::from((string) $account->status);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{kind: string, duration_s: int|null}>
     */
    private static function attachments(array $payload): array
    {
        $result = [];

        foreach (is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [] as $attachment) {
            if (is_array($attachment) && is_string($attachment['kind'] ?? null)) {
                $result[] = [
                    'kind' => $attachment['kind'],
                    'duration_s' => is_int($attachment['duration_s'] ?? null) ? $attachment['duration_s'] : null,
                ];
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{phone: string|null, own: bool}|null
     */
    private static function contact(array $payload): ?array
    {
        $contact = $payload['contact'] ?? null;

        return is_array($contact) ? [
            'phone' => is_string($contact['phone'] ?? null) ? $contact['phone'] : null,
            'own' => ($contact['own'] ?? false) === true,
        ] : null;
    }

    /**
     * @param  list<array{kind: string, duration_s: int|null}>  $attachments
     * @param  array{phone: string|null, own: bool}|null  $contact
     */
    private static function kind(?string $body, array $attachments, ?array $contact, MessageAuthor $author): MessageKind
    {
        return match (true) {
            $contact !== null => MessageKind::Contact,
            $author === MessageAuthor::Client && $body === '/start' && $attachments === [] => MessageKind::Start,
            $attachments !== [] && $attachments[0]['kind'] === 'voice' => MessageKind::Voice,
            $attachments !== [] && ($body === null || $body === '') => MessageKind::Attachment,
            default => MessageKind::Text,
        };
    }

    private static function moment(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }

    private static function nullable(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
