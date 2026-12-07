<?php

namespace App\Modules\Messaging\Data;

/**
 * Контакт, яким поділились у чаті (арх. 4.5, 13.2): номер як його дав канал і чи це контакт самого відправника
 * (Telegram: contact.user_id == from.id) — лише такий номер підтверджений.
 */
final readonly class InboundContact
{
    public function __construct(
        public string $phone,
        public bool $own,
    ) {}
}
