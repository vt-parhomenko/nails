<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Messaging\Enums\ChannelKind;
use App\Modules\Messaging\Enums\ConversationAiState;
use Carbon\CarbonImmutable;

/**
 * Розмова в скриньці майстра (задача 2.1.3, арх. 4.7, 8.6.5): з ким (клієнтка, ідентичність у каналі), хто відповідає
 * (ai_state, пауза AI до ai_resume_at, «не повертати автоматично»), чи чекає майстра і чому, непрочитане, останнє
 * повідомлення й чи можна відповісти кожним каналом.
 */
final readonly class ConversationView
{
    /**
     * @param  list<ReplyChannel>  $replyChannels
     */
    public function __construct(
        public string $id,
        public ChannelKind $channel,
        public string $displayName,
        public ?string $clientId,
        public ?string $clientName,
        public bool $clientBlocked,
        public ?ChannelIdentityView $identity,
        public ConversationAiState $aiState,
        public ?CarbonImmutable $aiResumeAt,
        public bool $pinHuman,
        public bool $needsAttention,
        public ?string $handoffReason,
        public int $unread,
        public ?MessageView $lastMessage,
        public ?CarbonImmutable $lastMessageAt,
        public ?CarbonImmutable $lastInboundAt,
        public ?CarbonImmutable $lastStaffReplyAt,
        public array $replyChannels,
        public int $version,
    ) {}
}
