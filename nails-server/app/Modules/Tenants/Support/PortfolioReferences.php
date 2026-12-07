<?php

namespace App\Modules\Tenants\Support;

use App\Modules\Catalog\Contracts\ServiceDirectory;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Validation\ValidationException;

/**
 * Майстер і послуга, до яких можна прив'язати фото портфоліо (арх. 4.2): лише свої й не видалені. Чужий чи невідомий
 * id — 422 поля, а не 404: id приходять у тілі запиту.
 */
#[Scoped]
final readonly class PortfolioReferences
{
    public function __construct(
        private TenantDirectory $tenants,
        private ServiceDirectory $services,
    ) {}

    /**
     * @throws ValidationException
     */
    public function assert(?string $staffId, ?string $serviceId): void
    {
        $errors = [];

        if ($staffId !== null && $this->tenants->staffMember($staffId) === null) {
            $errors['staff_id'] = (string) __('tenants.portfolio.staff_unknown');
        }

        if ($serviceId !== null && $this->services->find($serviceId) === null) {
            $errors['service_id'] = (string) __('tenants.portfolio.service_unknown');
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
