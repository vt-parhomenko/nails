<?php

namespace App\Modules\Tenants\Exceptions;

use RuntimeException;

/**
 * Користувач із цим телефоном уже учасник тенанта (tenant:staff:add): одна людина — одне членство й один живий
 * запис staff у тенанті (арх. 4.1, 4.12).
 */
final class StaffMemberExists extends RuntimeException
{
    public function __construct(public readonly string $staffId)
    {
        parent::__construct("The user is already a member of the tenant as staff [{$staffId}].");
    }
}
