<?php

namespace App\Modules\Identity\Data;

use Carbon\CarbonImmutable;

/**
 * Виданий токен майстра: відкритий текст «<uuid>|<секрет>» існує лише в цій відповіді, у БД — SHA-256 секрету.
 */
final readonly class IssuedToken
{
    public function __construct(
        public string $plainTextToken,
        public string $tenantId,
        public CarbonImmutable $expiresAt,
    ) {}
}
