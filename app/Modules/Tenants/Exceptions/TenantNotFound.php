<?php

namespace App\Modules\Tenants\Exceptions;

use RuntimeException;

/**
 * Тенанта немає (консоль оператора: slug чи id не знайдено).
 */
final class TenantNotFound extends RuntimeException
{
    public function __construct(public readonly string $tenant)
    {
        parent::__construct("Tenant [{$tenant}] is not found.");
    }
}
