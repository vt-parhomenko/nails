<?php

namespace App\Modules\Messaging\Enums;

/** Як канал коштує (ChannelCapabilities, арх. 13.1): безкоштовно (Telegram), за сегмент (SMS), за повідомлення (Viber). */
enum CostModel: string
{
    case Free = 'free';
    case PerSegment = 'per_segment';
    case PerMessage = 'per_message';
}
