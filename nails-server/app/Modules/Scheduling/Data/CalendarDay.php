<?php

namespace App\Modules\Scheduling\Data;

/**
 * Одна локальна дата тенанта в календарі з днями всіх видимих майстрів.
 */
final readonly class CalendarDay
{
    /**
     * @param  string  $date  Y-m-d у поясі тенанта
     * @param  list<StaffDay>  $staff
     */
    public function __construct(
        public string $date,
        public array $staff,
    ) {}
}
