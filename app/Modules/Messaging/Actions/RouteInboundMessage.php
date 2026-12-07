<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Ai\Contracts\ClientAgent;
use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Identity\Data\Member;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Modules\Messaging\Enums\HandoffReason;
use App\Modules\Messaging\Events\ConversationChanged;
use App\Modules\Messaging\Support\ConversationAccess;
use App\Modules\Messaging\Support\ConversationRows;
use App\Modules\Messaging\Support\ConversationViews;
use App\Modules\Notifications\Actions\NotifyStaffMembers;
use App\Modules\Notifications\Data\StaffNotice;
use App\Modules\Notifications\Enums\StaffNotificationType;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Хто відповідає на нове повідомлення клієнтки (арх. 8.6.5, 9.3, 13.1 крок 5; задача 2.1.3), у транзакції тенанта під
 * FOR UPDATE розмови:
 *
 * - натиск Start — нічого: вітання бота — задача 2.3.4;
 * - клієнтка в чорному списку — розмова чекає на майстра (blacklisted) без сповіщення (арх. 8.6.6, 13.1);
 * - human_active: тиша AI минула й «не повертати» не обрано — AI відновлюється на це повідомлення (ai_active), інакше
 *   розмова чекає на майстра (master_replying);
 * - ai_blocked (охоронець) — майстру (ai_blocked); template_only (ліміти, недоступний OpenRouter) — майстру (limits);
 * - ai_active — клієнтському агенту, якщо він відповідає в тенанті (ClientAgent::available(); поки агента немає,
 *   задача 2.5.1, — ні), інакше майстру (client_agent_off).
 *
 * «Майстру» — needs_attention і handoff_reason, а сповіщення inbox.attention (стрічка, realtime notification.created,
 * push за прапорцем) — учасникам, що бачать розмову (арх. 5.6), лише коли розмова щойно почала чекати на майстра або
 * майстер уже прочитав попереднє (це перше непрочитане): серія повідомлень дає одне сповіщення. Повтор задачі не
 * дублює сповіщення (dedupe_key за повідомленням). Повідомлення, з якими агент упорається сам, сповіщень не дають
 * (арх. 9.3). Будь-що — realtime conversation.message.
 *
 * Охоронець (2.6) і клієнтський агент (2.5) приєднаються до MessageReceived власними слухачами; обмеження AI клієнтки
 * (client_ai_restrictions, 2.6.3) і ліміти (2.5.4) — теж там.
 */
final readonly class RouteInboundMessage
{
    public function __construct(
        private ConversationAccess $access,
        private ClientAgent $agent,
        private ClientDirectory $clients,
        private ChannelIdentities $identities,
        private NotifyStaffMembers $notify,
        private Dispatcher $events,
    ) {}

    public function handle(Connection $db, string $tenantId, string $conversationId, string $messageId): void
    {
        $row = ConversationRows::lock($db, $tenantId, $conversationId);
        $message = $db->table('messages')->where('tenant_id', $tenantId)->where('id', $messageId)->first(['direction', 'author_type', 'body', 'payload']);

        if ($row === null || $message === null || $message->direction !== 'in') {
            return;
        }

        $clientId = is_string($row->client_id) ? $row->client_id : null;
        $isStart = $message->body === '/start' && in_array($message->payload, ['{}', null], true);
        $reason = $isStart ? null : $this->reason($db, $tenantId, $conversationId, $row, $clientId);

        if ($reason !== null) {
            $db->update(
                'update conversations set needs_attention = true, handoff_reason = ?, version = version + 1, updated_at = now() where tenant_id = ? and id = ?',
                [$reason->value, $tenantId, $conversationId],
            );

            // Перше непрочитане чи розмова щойно почала чекати — сповістити; інакше попереднє сповіщення ще актуальне.
            if ($reason->notifiesStaff() && (! (bool) $row->needs_attention || (int) $row->unread_for_staff <= 1)) {
                $this->notifyStaff($db, $tenantId, $conversationId, $messageId, $row, $clientId, $reason);
            }
        }

        $this->events->dispatch(new ConversationChanged($tenantId, $conversationId, $this->access->staffIds($tenantId, $clientId)));
    }

    /** Чому повідомлення має побачити майстер, або null — відповідає клієнтський агент. */
    private function reason(Connection $db, string $tenantId, string $conversationId, stdClass $row, ?string $clientId): ?HandoffReason
    {
        if ($clientId !== null && $this->clients->blockedIds([$clientId]) !== []) {
            return HandoffReason::Blacklisted;
        }

        $state = ConversationAiState::from((string) $row->ai_state);

        if ($state === ConversationAiState::HumanActive && ! (bool) $row->pin_human && (bool) $row->resume_due) {
            // Тиша минула: AI відновлюється на наступне повідомлення клієнтки (арх. 8.6.5), першим не пише.
            $db->update(<<<'SQL'
                update conversations
                   set ai_state = 'ai_active', ai_resume_at = null, handoff_reason = null, version = version + 1, updated_at = now()
                 where tenant_id = ? and id = ?
                SQL, [$tenantId, $conversationId]);
            $state = ConversationAiState::AiActive;
        }

        return match ($state) {
            ConversationAiState::HumanActive => HandoffReason::MasterReplying,
            ConversationAiState::AiBlocked => HandoffReason::AiBlocked,
            ConversationAiState::TemplateOnly => HandoffReason::Limits,
            ConversationAiState::AiActive => $this->agent->available($tenantId) ? null : HandoffReason::ClientAgentOff,
        };
    }

    private function notifyStaff(Connection $db, string $tenantId, string $conversationId, string $messageId, stdClass $row, ?string $clientId, HandoffReason $reason): void
    {
        $members = $this->access->audience($tenantId, $clientId);

        if ($members === []) {
            return;
        }

        $client = $clientId === null ? null : ($this->clients->summaries([$clientId])[$clientId] ?? null);
        $name = ConversationViews::displayName($client?->displayName, $this->identities->find((string) $row->channel_identity_id));
        $channel = ChannelKind::from((string) $row->channel);

        $this->notify->handle($db, $tenantId, array_map(static fn (Member $member): string => $member->userId, $members), new StaffNotice(
            type: StaffNotificationType::InboxAttention,
            title: (string) __('notifications.inbox.attention_title', ['name' => $name]),
            body: (string) __("notifications.inbox.attention_body.{$reason->value}", ['channel' => __("conversations.channel.{$channel->value}")]),
            data: ['conversation_id' => $conversationId, 'client_id' => $clientId, 'reason' => $reason->value],
            dedupeKey: "inbox.attention:{$messageId}",
        ));
    }
}
