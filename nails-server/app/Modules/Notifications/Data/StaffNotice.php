<?php

namespace App\Modules\Notifications\Data;

use App\Modules\Notifications\Enums\StaffNotificationType;

/**
 * Сповіщення майстру (рядок staff_notifications і push, арх. 9.3): готовий текст українською й машинні поля для
 * застосунку. $dedupeKey — «не більше одного такого сповіщення користувачу» (звіт за день, поріг за період).
 */
final readonly class StaffNotice
{
    /**
     * @param  array<string, scalar|null>  $data
     */
    public function __construct(
        public StaffNotificationType $type,
        public string $title,
        public string $body,
        public array $data = [],
        public ?string $dedupeKey = null,
    ) {}
}
