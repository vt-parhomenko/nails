<?php

namespace App\Platform\Tenancy\Exceptions;

use LogicException;

/**
 * Код звернувся до тенантних даних без контексту тенанта або з некоректним tenant_id.
 * Це завжди помилка в коді: доступ закрито, а не «показати все».
 */
final class MissingTenantContext extends LogicException
{
    public static function make(): self
    {
        return new self('Tenant context is not set.');
    }

    public static function invalidId(): self
    {
        return new self('Tenant id must be a UUID.');
    }

    public static function forJob(object $job): self
    {
        return new self(sprintf('Tenant job %s has no valid tenant id and will not run.', $job::class));
    }
}
