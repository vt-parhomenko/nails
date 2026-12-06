<?php

namespace App\Modules\Tenants\Data;

/**
 * Майстер для API майстра (GET/PATCH /api/v1/staff, арх. 4.2, 7.4).
 */
final readonly class StaffView
{
    public function __construct(
        public string $id,
        public string $displayName,
        public ?string $bio,
        public ?string $color,
        public int $position,
        public bool $isBookable,
        public bool $isActive,
        /** Має обліковий запис для входу (user_id). */
        public bool $hasAccount,
        public int $version,
    ) {}
}
