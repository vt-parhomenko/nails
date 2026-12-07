<?php

namespace App\Modules\Messaging\Http\Resources;

use App\Modules\Messaging\Data\ConversationView;
use App\Modules\Messaging\Data\ReplyChannel;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use stdClass;

/**
 * Розмова в скриньці майстра (GET /conversations, GET /conversations/{id} і відповіді дій, арх. 7.4, 8.6.5; задача
 * 2.1.3). Моменти — у зсуві часового поясу тенанта.
 *
 * @property-read ConversationView|stdClass $resource рядок сторінки (курсор) або саме подання
 */
final class ConversationResource extends JsonResource
{
    public function __construct(private readonly ConversationView $conversation, private readonly string $timezone, ?stdClass $row = null)
    {
        parent::__construct($row ?? $conversation);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $conversation = $this->conversation;
        $clientId = $conversation->clientId;
        $client = $clientId === null ? null : [
            'id' => $clientId,
            'display_name' => (string) $conversation->clientName,
            /** У чорному списку: помічник їй не відповідає, онлайн-запис недоступний. */
            'blocked' => $conversation->clientBlocked,
        ];
        $identity = $conversation->identity;

        return [
            'id' => $conversation->id,
            /** Канал розмови: `telegram`, `viber`, `instagram`, `sms`. */
            'channel' => $conversation->channel->value,
            /** Як підписати розмову: ім'я з картки клієнтки, з профілю каналу, @username або «Без імені». */
            'display_name' => $conversation->displayName,
            /** Клієнтка (картка) або `null` — ще не відомо, хто це (розмову бачить лише власниця). */
            'client' => $client,
            /**
             * Клієнтка в каналі: `link_status` (`verified`, `by_staff`, `candidate` — «Можливо, це …» з «Об'єднати»,
             * `unlinked`), ім'я й username з профілю, чи заблокувала бота.
             */
            'identity' => $identity === null ? null : [
                'id' => $identity->id,
                'link_status' => $identity->linkStatus->value,
                'display_name' => $identity->displayName,
                'username' => $identity->username,
                'bot_blocked' => $identity->blockedBotAt !== null,
            ],
            /**
             * Хто відповідає: `ai_active` — AI-помічник; `human_active` — майстер (AI на паузі до `ai_resume_at` або, з
             * `pin_human`, доки майстер не поверне його); `ai_blocked` — AI для клієнтки вимкнено захистом; `template_only`
             * — помічник зараз лише надсилає шаблон (ліміти).
             */
            'ai_state' => $conversation->aiState->value,
            /**
             * До коли AI на паузі («AI на паузі до 16:20»); `null` — без строку.
             *
             * @format date-time
             */
            'ai_resume_at' => $this->moment($conversation->aiResumeAt),
            /** «Не повертати автоматично». */
            'pin_human' => $conversation->pinHuman,
            /** Клієнтка чекає на відповідь майстра (фільтр «Потребують уваги»). */
            'needs_attention' => $conversation->needsAttention,
            /**
             * Чому розмова в майстра: `client_agent_off` — помічник не відповідає клієнтам, `master_replying` — майстер веде
             * розмову, `ai_blocked`, `limits`, `blacklisted`; `null` — відповідає помічник.
             */
            'handoff_reason' => $conversation->handoffReason,
            /** Непрочитаних повідомлень клієнтки. */
            'unread' => (int) $conversation->unread,
            /** Останнє повідомлення (текст скорочено до 200 символів) або `null`. */
            'last_message' => $conversation->lastMessage === null ? null : new MessageResource($conversation->lastMessage, $this->timezone),
            /** @format date-time */
            'last_message_at' => $this->moment($conversation->lastMessageAt),
            /**
             * Останнє повідомлення від клієнтки.
             *
             * @format date-time
             */
            'last_inbound_at' => $this->moment($conversation->lastInboundAt),
            /**
             * Остання відповідь майстра.
             *
             * @format date-time
             */
            'last_staff_reply_at' => $this->moment($conversation->lastStaffReplyAt),
            /**
             * Чим можна відповісти: канал розмови й SMS. Недоступний — з причиною `reason`: `bot_blocked` — клієнтка
             * заблокувала бота, `not_started`, `account_unavailable` — бота відключено чи токен недійсний, `not_connected`
             * — каналу немає (SMS — з етапу 2.2), `client_erased`.
             */
            'reply_channels' => collect($conversation->replyChannels)->map(fn (ReplyChannel $option): array => [
                'channel' => $option->channel->value,
                'available' => $option->available,
                'reason' => $option->reason,
            ])->values()->all(),
            'version' => (int) $conversation->version,
        ];
    }

    private function moment(?CarbonInterface $moment): ?string
    {
        return $moment?->toImmutable()->setTimezone($this->timezone)->toIso8601String();
    }
}
