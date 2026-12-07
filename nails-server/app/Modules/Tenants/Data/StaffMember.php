<?php

namespace App\Modules\Tenants\Data;

/**
 * Майстер тенанта для інших модулів: чи працює (is_active), чи приймає онлайн-запис від клієнтів (is_bookable)
 * і ім'я для інтерфейсу (display_name).
 */
final readonly class StaffMember
{
    public function __construct(
        public string $id,
        public bool $isActive,
        public bool $isBookable,
        public string $displayName,
    ) {}
}
