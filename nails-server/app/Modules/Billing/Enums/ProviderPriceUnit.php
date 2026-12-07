<?php

namespace App\Modules\Billing\Enums;

/**
 * Одиниця тарифу провайдера (provider_prices.unit, арх. 4.1): поки лише сегмент SMS (TurboSMS, етап 2).
 */
enum ProviderPriceUnit: string
{
    case SmsSegment = 'sms_segment';
}
