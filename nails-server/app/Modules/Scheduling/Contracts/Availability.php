<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\AvailabilityQuery;
use App\Modules\Scheduling\Data\DaySlots;
use App\Modules\Scheduling\Data\ServiceSpec;
use Carbon\CarbonImmutable;

/**
 * Вільні вікна для інших модулів (арх. 3.2, правило 2; алгоритм — арх. 6.2–6.4): повторна перевірка слоту під lock,
 * вибір майстра для «будь-якого» і альтернативи при 409 (Booking). Викликається в транзакції тенанта; рахується з БД
 * без кешу. Вибір послуг і майстра перевіряє BookingTargets: тут невідповідний вибір дає порожній список.
 *
 * Запис майстром і перенесення (STAFF, задача 1.2.5) сітки не потребують: час довільний, перетин відсікає EXCLUDE,
 * а робочий час перевіряє withinWorkingHours() (поза ним — лише з явним outside_hours, арх. 6.1, 6.5).
 */
interface Availability
{
    /**
     * Майстри, яких рушій розгляне для запиту, у порядку staff.position: вказаний майстер (якщо він може) або для
     * «будь-якого» — усі активні, що виконують вибір (для CLIENT — ще й приймають онлайн-запис). Запис бере на них
     * advisory-lock до перевірки (арх. 6.5, крок 4), а потім перевіряє запитом, обмеженим ними (restrictedTo()).
     *
     * @return list<string>
     */
    public function candidates(AvailabilityQuery $query): array;

    /**
     * @return list<DaySlots> по днях діапазону за зростанням дати
     */
    public function slots(AvailabilityQuery $query): array;

    /**
     * serviceSpec вибору (арх. 6.1) у майстра $query->staffId на дату $query->from: тривалість і ціна — як у цього
     * майстра (staff_services), буфери — з основної послуги чи комбо, інакше з правил дати; позиції запису — у
     * ServiceSpec::$services. null — майстер неактивний чи не виконує вибір, вибір недоступний аудиторії або правил
     * запису немає.
     */
    public function serviceSpec(AvailabilityQuery $query): ?ServiceSpec;

    /**
     * Чи лежить ядро запису [start, start + durationMin) у робочому часі майстра (тижневий шаблон із винятками,
     * EffectiveSchedule) — суцільно, без перерв (арх. 6.1). Робочий час дати старту й наступної дати зливається, тож
     * нічна зміна до 24:00 і з 00:00 рахується одним проміжком. Буфери можуть виходити за межі робочого часу.
     */
    public function withinWorkingHours(string $staffId, CarbonImmutable $start, int $durationMin): bool;
}
