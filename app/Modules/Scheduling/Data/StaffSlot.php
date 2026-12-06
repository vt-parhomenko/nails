<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\NotOfferedReason;

/**
 * Майстер, який може почати запис у вікні Slot (арх. 6.2, 6.4).
 */
final readonly class StaffSlot
{
    public function __construct(
        public string $staffId,
        /**
         * Чи бачать це вікно клієнти (арх. 6.2): для CLIENT — завжди true; для STAFF — прапорець recommended,
         * тобто вікно лишилося б після мінімального часу, горизонту й ущільнення за правилами дати.
         */
        public bool $recommended,
        /** Робочі хвилини між цим записом і найближчою зайнятістю майстра того дня (0 — впритул); null — зайнятостей немає. */
        public ?int $gapMinutes,
        /**
         * Лише для STAFF: чому вікно не recommended — минуле, мінімальний час, горизонт чи ущільнення (задача 1.4.13);
         * null — recommended (або аудиторія CLIENT). Прапорців онлайн-запису рушій не враховує (арх. 6.8).
         */
        public ?NotOfferedReason $notOfferedReason = null,
    ) {}
}
