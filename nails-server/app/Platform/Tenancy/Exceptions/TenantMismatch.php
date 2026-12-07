<?php

namespace App\Platform\Tenancy\Exceptions;

use LogicException;

/**
 * Спроба змішати двох тенантів в одному контексті, транзакції чи моделі.
 */
final class TenantMismatch extends LogicException
{
    public static function context(): self
    {
        return new self('Tenant context is already bound to another tenant.');
    }

    public static function transaction(): self
    {
        return new self('An open transaction is bound to another tenant (or to none).');
    }

    public static function model(string $model): self
    {
        return new self(sprintf('Model %s belongs to another tenant than the current context.', $model));
    }
}
