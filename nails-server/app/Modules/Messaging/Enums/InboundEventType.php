<?php

namespace App\Modules\Messaging\Enums;

/**
 * Що сталося в каналі (розібрана вхідна подія драйвера, арх. 13.1): повідомлення (текст, голосове, вкладення),
 * контакт, Start з параметром, натиск callback-кнопки, дозвіл писати (Mini App requestWriteAccess), блокування й
 * розблокування бота, звіт про доставку. Не колонка БД: inbound_events.type — сирий тип драйвера.
 */
enum InboundEventType: string
{
    case Message = 'message';
    case Contact = 'contact';
    case Start = 'start';
    case Callback = 'callback';
    case WriteAccess = 'write_access';
    case Blocked = 'blocked';
    case Unblocked = 'unblocked';
    case Delivery = 'delivery';

    /** Подія додає повідомлення клієнта в стрічку розмови (решта змінює лише ідентичність чи статус доставки). */
    public function addsMessage(): bool
    {
        return $this === self::Message || $this === self::Contact || $this === self::Start;
    }

    /** Подію ініціював сам клієнт у чаті з ботом, тож бот може йому писати (арх. 4.5, can_message). */
    public function opensChat(): bool
    {
        return in_array($this, [self::Message, self::Contact, self::Start, self::Callback, self::WriteAccess, self::Unblocked], true);
    }
}
