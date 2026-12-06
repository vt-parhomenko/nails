<?php

namespace App\Modules\Billing\Enums;

/**
 * Витрата, що не належить тенанту (system_costs.kind, арх. 4.1): SMS з кодами входу, ключі OpenRouter nonprod (staging,
 * CI, evals) і bench (бенч STT, експерименти) — щоденна дельта з Management API (задача 1.5.2), інше.
 */
enum SystemCostKind: string
{
    case OtpSms = 'otp_sms';
    case Nonprod = 'nonprod';
    case SttBench = 'stt_bench';
    case Other = 'other';
}
