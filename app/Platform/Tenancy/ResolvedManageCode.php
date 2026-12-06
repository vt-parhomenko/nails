<?php

namespace App\Platform\Tenancy;

/**
 * Запис за кодом посилання керування /b/{code} (ManageCodeResolver::resolve(), задача 1.3.3): тенант і id запису.
 */
final readonly class ResolvedManageCode
{
    public function __construct(
        public string $tenantId,
        public string $appointmentId,
    ) {}
}
