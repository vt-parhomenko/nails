<?php

namespace App\Modules\Identity\Data;

/**
 * Запит входу майстра (POST /api/v1/auth/token, арх. 7.3): телефон уже нормалізовано в E.164.
 * tenantId — кабінет, якщо членств кілька; без нього береться найстаріше активне членство.
 */
final readonly class StaffLogin
{
    public function __construct(
        public string $phoneE164,
        public string $code,
        public string $deviceId,
        public string $deviceName,
        public ?string $tenantId = null,
    ) {}
}
