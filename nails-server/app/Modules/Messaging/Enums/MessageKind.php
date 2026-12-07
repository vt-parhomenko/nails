<?php

namespace App\Modules\Messaging\Enums;

/**
 * Що в повідомленні для показу в скриньці (задача 2.1.3): текст, голосове (з розшифровкою, коли є, — 2.5.5), інше
 * вкладення (описом без файлу), контакт, натиск Start у боті. Виводиться з body і payload, у БД окремо не зберігається.
 */
enum MessageKind: string
{
    case Text = 'text';
    case Voice = 'voice';
    case Attachment = 'attachment';
    case Contact = 'contact';
    case Start = 'start';
}
