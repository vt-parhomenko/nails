<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\IdentityPhoneSource;

/**
 * Телефон, який повідомила ідентичність каналу (арх. 4.5): E.164, джерело й чи підтверджено, що це номер самої людини
 * (свій контакт Telegram: contact.user_id == from.id; номер, внесений майстром). Підтверджений номер склеює автоматично,
 * непідтверджений дає лише candidate.
 */
final readonly class PhoneClaim
{
    public function __construct(
        public string $phoneE164,
        public IdentityPhoneSource $source,
        public bool $verified,
    ) {}
}
