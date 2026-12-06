<?php

namespace App\Modules\Catalog\Data;

/**
 * Налаштування послуги для майстра (staff_services, арх. 4.3, 6.1): чи виконує він її і власні ціна (копійки)
 * й тривалість — null означає «як у послузі».
 */
final readonly class StaffServiceOverride
{
    public function __construct(
        public string $serviceId,
        public bool $isEnabled = true,
        public ?int $priceAmount = null,
        public ?int $durationMin = null,
    ) {}

    /** Збігається з поведінкою без рядка staff_services: виконує за ціною й тривалістю послуги. */
    public function isDefault(): bool
    {
        return $this->isEnabled && $this->priceAmount === null && $this->durationMin === null;
    }
}
