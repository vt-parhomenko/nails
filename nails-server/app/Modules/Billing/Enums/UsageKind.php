<?php

namespace App\Modules\Billing\Enums;

/**
 * Вид платної операції (usage_events.kind, credit_ledger.usage_kind, арх. 4.9, 8.9). AI — це llm і stt: на них діє
 * денний ліміт AI тенанта. Інші платні послуги (не LLM, не STT, не SMS) — other.
 */
enum UsageKind: string
{
    case Llm = 'llm';
    case Stt = 'stt';
    case Sms = 'sms';
    case Other = 'other';

    /** Чи рахується в денний ліміт AI (арх. 8.9). */
    public function isAi(): bool
    {
        return $this === self::Llm || $this === self::Stt;
    }
}
