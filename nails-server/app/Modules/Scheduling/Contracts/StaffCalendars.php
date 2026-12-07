<?php

namespace App\Modules\Scheduling\Contracts;

use App\Modules\Scheduling\Data\Calendar;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Support\LocalDateRange;

/**
 * Розгорнутий календар майстрів (арх. 7.4, 10.7): для кожної дати й майстра — ефективний робочий час і перерви (тижневий
 * шаблон із винятками, EffectiveSchedule) і записи, що починаються цього дня (крім скасованих і відхилених). Той самий,
 * що GET /api/v1/calendar; його читають інструменти агента майстра get_day і get_schedule та розклад у промпті
 * (задача 1.5.5, арх. 8.5.2–8.5.3). Хто які майстри бачить — вирішує викликач (Member::staffFor/staffScope).
 * Викликається в транзакції тенанта (RLS).
 */
interface StaffCalendars
{
    /**
     * @param  list<string>  $staffIds  майстри в порядку показу
     */
    public function build(TenantProfile $tenant, LocalDateRange $range, array $staffIds): Calendar;
}
