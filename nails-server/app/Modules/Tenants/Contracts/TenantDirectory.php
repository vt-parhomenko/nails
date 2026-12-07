<?php

namespace App\Modules\Tenants\Contracts;

use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\TenantStatus;

/**
 * Тенант і його персонал для інших модулів (арх. 3.2, правило 2). Викликається в транзакції тенанта:
 * RLS і TenantScope показують лише поточного тенанта.
 */
interface TenantDirectory
{
    /**
     * Часовий пояс IANA тенанта (локальні дати й часи розкладу — у ньому, арх. 4.0) або null, якщо тенанта не видно.
     */
    public function timezone(string $tenantId): ?string;

    /**
     * Профіль тенанта або null, якщо його не видно.
     */
    public function profile(string $tenantId): ?TenantProfile;

    /**
     * Публічне посилання на сторінку запису тенанта з міткою джерела link (TenantLinks, арх. 7.4) або null, якщо тенанта
     * не видно — для тексту розсилки агента («{посилання}», задача 1.5.6, арх. 8.5.3).
     */
    public function bookingUrl(string $tenantId): ?string;

    /**
     * Статус тенанта (active / suspended, tenant:suspend|resume) або null, якщо тенанта не видно (задача 1.2.9).
     */
    public function status(string $tenantId): ?TenantStatus;

    /**
     * Версія календаря тенанта (tenants.calendar_version, арх. 6.5): зростає в тій самій транзакції, що й будь-яка
     * зміна записів, розкладу, правил чи послуг, тож годиться для ключа кешу доступності. null — тенанта не видно.
     */
    public function calendarVersion(string $tenantId): ?int;

    /**
     * Майстер або null, якщо його немає чи його видалено (soft delete).
     */
    public function staffMember(string $staffId): ?StaffMember;

    /**
     * Активні майстри тенанта в порядку position, потім імені (без видалених і вимкнених).
     *
     * @return list<StaffMember>
     */
    public function activeStaff(): array;

    /**
     * Майстер для клієнтського (онлайн) запису (арх. 6.1, 11.6): вказаний — якщо він активний і приймає онлайн-запис;
     * не вказаний — єдиний такий майстер тенанта (соло). null — майстра не знайдено, він не приймає онлайн-запис або
     * таких майстрів кілька (тоді вибір майстра чи «будь-який вільний» — Scheduling\Contracts\BookingTargets, 1.2.4).
     */
    public function staffForClientBooking(?string $staffId): ?StaffMember;
}
