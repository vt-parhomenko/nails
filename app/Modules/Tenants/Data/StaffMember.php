<?php

namespace App\Modules\Tenants\Data;

/**
 * Майстер тенанта для інших модулів: чи працює (is_active) і чи приймає онлайн-запис від клієнтів (is_bookable).
 */
final readonly class StaffMember
{
    public function __construct(
        public string $id,
        public bool $isActive,
        public bool $isBookable,
    ) {}
}
