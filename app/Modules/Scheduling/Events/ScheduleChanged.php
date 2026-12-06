<?php

namespace App\Modules\Scheduling\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Розклад майстра змінився (арх. 3.2, задача 1.2.2): нова версія тижневого шаблону або створено, змінено чи
 * видалено виняток. Після коміту; calendar_version++ робить сама Action у своїй транзакції (арх. 6.5).
 *
 * Purge сторінок не потрібен: у кешованому HTML (лендінг, bootstrap сторінки запису) розкладу немає, а доступність
 * не кешується на edge (арх. 11.3). Підписники з'являться з realtime (calendar.changed, 1.2.11).
 */
final readonly class ScheduleChanged implements ShouldDispatchAfterCommit
{
    /**
     * @param  string  $fromDate  перша змінена локальна дата Y-m-d
     * @param  string|null  $toDate  остання змінена дата включно; null — безстроково (нова версія шаблону)
     */
    public function __construct(
        public string $tenantId,
        public string $slug,
        public string $staffId,
        public string $fromDate,
        public ?string $toDate,
    ) {}
}
