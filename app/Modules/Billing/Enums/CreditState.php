<?php

namespace App\Modules\Billing\Enums;

/**
 * Стан кредитів тенанта для застосунку (GET /api/v1/usage): ok — залишок понад 20 %, low — 20 % і менше, critical — 5 %
 * і менше, exhausted — кредитів немає, платні операції (AI, SMS) зупинено (арх. 8.9).
 */
enum CreditState: string
{
    case Ok = 'ok';
    case Low = 'low';
    case Critical = 'critical';
    case Exhausted = 'exhausted';
}
