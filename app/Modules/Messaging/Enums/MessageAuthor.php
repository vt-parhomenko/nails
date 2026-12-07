<?php

namespace App\Modules\Messaging\Enums;

/**
 * Автор повідомлення (messages.author_type, глосарій арх. 1.4): клієнт, AI-помічник, майстер, система. Перелік
 * збігається з CHECK колонки (тест звіряє їх).
 */
enum MessageAuthor: string
{
    case Client = 'client';
    case Agent = 'agent';
    case Staff = 'staff';
    case System = 'system';
}
