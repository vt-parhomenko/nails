<?php

namespace App\Modules\Clients\Enums;

/**
 * Звідки телефон ідентичності (channel_identities.phone_source, арх. 4.5): контакт Telegram (свій — підтверджений),
 * введено в чаті чи Mini App, вніс майстер, перенесено з веб-запису за deep link. Перелік збігається з CHECK колонки
 * (тест звіряє їх).
 */
enum IdentityPhoneSource: string
{
    case TelegramContact = 'telegram_contact';
    case Typed = 'typed';
    case Staff = 'staff';
    case WebLink = 'web_link';
}
