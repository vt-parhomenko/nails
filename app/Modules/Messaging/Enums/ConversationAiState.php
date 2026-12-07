<?php

namespace App\Modules\Messaging\Enums;

/**
 * Хто відповідає в розмові (conversations.ai_state, арх. 4.7, 8.6.5): AI, майстер (AI на паузі), AI заблоковано
 * охоронцем, лише шаблони (ліміти, недоступний OpenRouter). Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum ConversationAiState: string
{
    case AiActive = 'ai_active';
    case HumanActive = 'human_active';
    case AiBlocked = 'ai_blocked';
    case TemplateOnly = 'template_only';
}
