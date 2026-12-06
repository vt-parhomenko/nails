<?php

namespace App\Modules\Tenants\Exceptions;

use RuntimeException;

/**
 * Тенант із таким slug уже є (slug глобально унікальний, арх. 4.2).
 */
final class TenantAlreadyExists extends RuntimeException
{
    private function __construct(public readonly string $slug)
    {
        parent::__construct("Tenant with slug [{$slug}] already exists.");
    }

    public static function slug(string $slug): self
    {
        return new self($slug);
    }
}
