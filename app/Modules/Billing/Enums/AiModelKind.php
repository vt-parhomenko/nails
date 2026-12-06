<?php

namespace App\Modules\Billing\Enums;

/**
 * Вид моделі каталогу OpenRouter (ai_models.kind): мовна модель (ціна за токени) чи розпізнавання мовлення (ціна за
 * секунду аудіо).
 */
enum AiModelKind: string
{
    case Llm = 'llm';
    case Stt = 'stt';
}
