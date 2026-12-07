<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Ai\Contracts\ClientAgent;
use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Messaging\Data\ReplyChannel;
use App\Modules\Messaging\Data\StaffReply;
use App\Modules\Messaging\Enums\ChannelAccountStatus;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Modules\Messaging\Enums\HandoffReason;
use App\Modules\Messaging\Events\ConversationChanged;
use App\Modules\Messaging\Exceptions\ConversationNotFound;
use App\Modules\Messaging\Exceptions\ReplyChannelUnavailable;
use App\Modules\Messaging\Jobs\DeliverConversationMessage;
use App\Modules\Messaging\Support\ConversationAccess;
use App\Modules\Messaging\Support\ConversationRows;
use App\Modules\Messaging\Support\ReplyChannels;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Майстер відповідає клієнтці сам (POST /api/v1/conversations/{id}/messages, арх. 4.7, 8.6.5, 9.2; задача 2.1.3), у
 * транзакції запиту під FOR UPDATE розмови:
 *
 * 1. Канал — канал розмови (відповідь без фолбеку, арх. 9.2) або явно обраний майстром; недоступний (бота відключено,
 *    клієнтка заблокувала бота, SMS ще немає) — ReplyChannelUnavailable, нічого не пишеться.
 * 2. Повідомлення в стрічці: вихідне від майстра (author_user_id, staff_id у payload — ім'я в застосунку й префікс
 *    «{Ім'я} (майстер):» у каналі), доставка pending.
 * 3. Розмова переходить до майстра: human_active, ai_resume_at = now() + тиша AI тенанта (120 хв), кожна нова відповідь
 *    продовжує строк; з «Не повертати автоматично» (pin_human) — без строку; AI, вимкнений охоронцем (ai_blocked),
 *    лишається вимкненим. Майстер відповів — розмова не чекає на нього, непрочитане скинуто.
 * 4. Після коміту — доставка задачею DeliverConversationMessage і realtime conversation.message.
 *
 * Доставка поки напряму драйвером каналу; outbox (outbound_messages kind = staff_reply) — задача 2.1.2.
 */
final readonly class SendStaffReply
{
    /** Scope ключів Idempotency-Key маршруту (idempotent:conversation_reply, арх. 7.8): client:erase прибирає їхні відповіді. */
    public const string IDEMPOTENCY_SCOPE = 'conversation_reply';

    public function __construct(
        private ConversationAccess $access,
        private ReplyChannels $channels,
        private ChannelIdentities $identities,
        private ClientAgent $agent,
        private Dispatcher $events,
        private Bus $bus,
    ) {}

    /**
     * @return string id повідомлення
     *
     * @throws ConversationNotFound
     * @throws ReplyChannelUnavailable
     */
    public function handle(Connection $db, string $tenantId, string $conversationId, StaffReply $reply): string
    {
        $row = ConversationRows::lock($db, $tenantId, $conversationId) ?? throw new ConversationNotFound($conversationId);
        $channel = ChannelKind::from((string) $row->channel);
        $chosen = $reply->channel ?? $channel;
        $account = ConversationRows::accountStatus($db, $row->channel_account_id);
        $check = $this->channels->check(
            $chosen,
            $channel,
            $account === null ? null : ChannelAccountStatus::from($account),
            $this->identities->find((string) $row->channel_identity_id),
        );

        if (! $check->available) {
            throw new ReplyChannelUnavailable($chosen, $check->reason ?? ReplyChannel::REASON_NOT_CONNECTED);
        }

        $messageId = (string) Str::uuid7();
        $db->table('messages')->insert([
            'id' => $messageId,
            'tenant_id' => $tenantId,
            'conversation_id' => $conversationId,
            'direction' => 'out',
            'author_type' => 'staff',
            'author_user_id' => $reply->userId,
            'body' => $reply->text,
            'payload' => json_encode(['staff_id' => $reply->staffId], JSON_THROW_ON_ERROR),
            'delivery_status' => 'pending',
            'created_at' => $db->raw('now()'),
        ]);

        $blocked = ConversationAiState::from((string) $row->ai_state) === ConversationAiState::AiBlocked;
        $pinned = (bool) $row->pin_human;

        $db->update(<<<'SQL'
            update conversations
               set ai_state = ?,
                   ai_resume_at = now() + ?::integer * interval '1 minute',
                   handoff_reason = ?,
                   needs_attention = false,
                   unread_for_staff = 0,
                   last_message_at = greatest(coalesce(last_message_at, now()), now()),
                   last_staff_reply_at = now(),
                   version = version + 1,
                   updated_at = now()
             where tenant_id = ? and id = ?
            SQL, [
            $blocked ? ConversationAiState::AiBlocked->value : ConversationAiState::HumanActive->value,
            // null — без строку: AI заблоковано охоронцем чи майстер обрала «Не повертати автоматично».
            $blocked || $pinned ? null : $this->agent->silenceMinutes($tenantId),
            $blocked ? HandoffReason::AiBlocked->value : HandoffReason::MasterReplying->value,
            $tenantId,
            $conversationId,
        ]);

        // Явно після коміту (на будь-якому з'єднанні черги): відкочена відповідь не має піти клієнтці.
        $this->bus->dispatch((new DeliverConversationMessage($tenantId, $messageId))->afterCommit());
        $this->events->dispatch(new ConversationChanged($tenantId, $conversationId, $this->access->staffIds($tenantId, $row->client_id)));

        return $messageId;
    }
}
