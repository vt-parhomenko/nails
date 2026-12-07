<?php

namespace App\Modules\Messaging\Enums;

/**
 * Чому розмова чекає на майстра (conversations.handoff_reason разом із needs_attention, арх. 4.7, 8.6.5, 13.1; задача
 * 2.1.3): клієнтський агент не відповідає (вимкнений чи його ще немає — 2.5.1), майстер сам веде розмову (AI на паузі),
 * AI заблоковано охоронцем (2.6), спрацювали ліміти чи недоступний OpenRouter (template_only, 2.5.4), клієнтка в чорному
 * списку. CHECK колонки — лише формат коду: клієнтський агент (2.5) додає свої причини (handoff_to_master тощо).
 */
enum HandoffReason: string
{
    case ClientAgentOff = 'client_agent_off';
    case MasterReplying = 'master_replying';
    case AiBlocked = 'ai_blocked';
    case Limits = 'limits';
    case Blacklisted = 'blacklisted';

    /** Майстру летить сповіщення inbox.attention (арх. 9.3); про чорний список — лише позначка в скриньці (арх. 13.1). */
    public function notifiesStaff(): bool
    {
        return $this !== self::Blacklisted;
    }
}
