<?php

namespace App\Modules\Clients\Enums;

/**
 * Де клієнт дав згоду (client_consents.source, арх. 4.5).
 */
enum ConsentSource: string
{
    case Web = 'web';

    case TgMiniApp = 'tg_mini_app';

    case TgChat = 'tg_chat';

    case Viber = 'viber';

    case Instagram = 'instagram';
}
