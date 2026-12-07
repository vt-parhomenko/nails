<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Ai\Contracts\ClientAgent;
use App\Modules\Messaging\Enums\ConversationAiState;
use App\Modules\Messaging\Enums\HandoffReason;
use App\Modules\Messaging\Events\ConversationChanged;
use App\Modules\Messaging\Exceptions\AiStateLocked;
use App\Modules\Messaging\Exceptions\ConversationNotFound;
use App\Modules\Messaging\Support\ConversationAccess;
use App\Modules\Messaging\Support\ConversationRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Банер паузи AI в розмові (PUT /api/v1/conversations/{id}/ai-state, арх. 8.6.5; задача 2.1.3):
 * - ai_active — «Повернути AI зараз»: AI знову відповідає (на наступне повідомлення клієнтки, першим не пише), строк
 *   тиші й «не повертати» скинуто, розмова більше не чекає на майстра;
 * - human_active — майстер веде розмову сам: з pin_human — «Не повертати автоматично» (без строку), без — пауза AI на
 *   тишу тенанта (120 хв) від цього моменту.
 *
 * AI, вимкнений охоронцем (ai_blocked), звідси не повертається (AiStateLocked): це рішення щодо інциденту безпеки
 * (задача 2.6.3). Зміна пишеться в журнал дій (conversation.ai_state, без ПД), без змін — нічого.
 */
final readonly class ChangeConversationAiState
{
    public function __construct(
        private ConversationAccess $access,
        private ClientAgent $agent,
        private Dispatcher $events,
    ) {}

    /**
     * @throws ConversationNotFound
     * @throws AiStateLocked
     */
    public function handle(Connection $db, string $tenantId, string $conversationId, ConversationAiState $state, bool $pinHuman, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $row = ConversationRows::lock($db, $tenantId, $conversationId) ?? throw new ConversationNotFound($conversationId);
        $current = ConversationAiState::from((string) $row->ai_state);

        if ($current === ConversationAiState::AiBlocked) {
            throw new AiStateLocked;
        }

        $before = ['ai_state' => $current->value, 'pin_human' => (bool) $row->pin_human];

        if ($state === ConversationAiState::AiActive) {
            if ($current === ConversationAiState::AiActive && ! $before['pin_human'] && ! (bool) $row->needs_attention) {
                return;
            }

            $db->update(<<<'SQL'
                update conversations
                   set ai_state = 'ai_active', ai_resume_at = null, pin_human = false, needs_attention = false,
                       handoff_reason = null, version = version + 1, updated_at = now()
                 where tenant_id = ? and id = ?
                SQL, [$tenantId, $conversationId]);
        } elseif ($state === ConversationAiState::HumanActive) {
            if ($current === ConversationAiState::HumanActive && $pinHuman && $before['pin_human']) {
                return;
            }

            $db->update(<<<'SQL'
                update conversations
                   set ai_state = 'human_active', ai_resume_at = now() + ?::integer * interval '1 minute', pin_human = ?,
                       handoff_reason = ?, version = version + 1, updated_at = now()
                 where tenant_id = ? and id = ?
                SQL, [
                $pinHuman ? null : $this->agent->silenceMinutes($tenantId),
                $pinHuman ? 'true' : 'false',
                HandoffReason::MasterReplying->value,
                $tenantId,
                $conversationId,
            ]);
        } else {
            throw new InvalidArgumentException("The master cannot set the {$state->value} AI state.");
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'conversation',
            entityId: $conversationId,
            operation: 'conversation.ai_state',
            before: $before,
            after: ['ai_state' => $state->value, 'pin_human' => $state === ConversationAiState::HumanActive && $pinHuman],
            userId: $userId,
        );

        $this->events->dispatch(new ConversationChanged($tenantId, $conversationId, $this->access->staffIds($tenantId, $row->client_id)));
    }
}
