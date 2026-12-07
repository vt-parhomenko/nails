<?php

namespace App\Modules\Messaging\Enums;

use App\Modules\Clients\Enums\IdentityChannel;

/**
 * Канал зв'язку з клієнтами (арх. 13.1): channel_accounts.channel (без sms — CHECK), conversations.channel; ті самі
 * значення, що й Clients\Enums\IdentityChannel ідентичностей. Перелік збігається з CHECK колонок (тест звіряє їх).
 */
enum ChannelKind: string
{
    case Telegram = 'telegram';
    case Viber = 'viber';
    case Instagram = 'instagram';
    case Sms = 'sms';

    /** Джерело вхідних подій вебхука цього каналу (inbound_events.source). */
    public function inboundSource(): InboundSource
    {
        return match ($this) {
            self::Telegram => InboundSource::Telegram,
            self::Viber => InboundSource::Viber,
            self::Instagram => InboundSource::Meta,
            self::Sms => InboundSource::TurboSms,
        };
    }

    public function identityChannel(): IdentityChannel
    {
        return IdentityChannel::from($this->value);
    }

    /** Чи має канал підключений акаунт тенанта (бот) — у SMS акаунт системний (арх. 4.7). */
    public function hasAccounts(): bool
    {
        return $this !== self::Sms;
    }
}
