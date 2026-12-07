<?php

namespace App\Modules\Messaging\Enums;

/**
 * Звідки прийшла вхідна подія (inbound_events.source, арх. 4.7): вебхук Telegram, Viber, Meta (Instagram) чи DLR
 * TurboSMS. Перелік збігається з CHECK колонки (тест звіряє їх).
 */
enum InboundSource: string
{
    case Telegram = 'telegram';
    case Viber = 'viber';
    case Meta = 'meta';
    case TurboSms = 'turbosms';

    public function channel(): ChannelKind
    {
        return match ($this) {
            self::Telegram => ChannelKind::Telegram,
            self::Viber => ChannelKind::Viber,
            self::Meta => ChannelKind::Instagram,
            self::TurboSms => ChannelKind::Sms,
        };
    }
}
