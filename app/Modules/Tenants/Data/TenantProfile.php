<?php

namespace App\Modules\Tenants\Data;

use App\Modules\Tenants\Enums\AddressPrecision;
use App\Modules\Tenants\Enums\TenantMode;

/**
 * Тенант для інших модулів (GET /me, форматування часу й грошей у відповідях API, арх. 7.1; реквізити в тексті
 * згоди й публічні контакти для contact_master, 1.1.6) і профіль майстра (GET/PATCH /tenant, «Поділитись», 1.2.12).
 * show_in_catalog сюди свідомо не входить: API його не віддає (арх. 4.2, 7.4).
 */
final readonly class TenantProfile
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $name,
        public TenantMode $mode,
        public string $timezone,
        public string $currency,
        public int $calendarVersion,
        /** Юридична назва для тексту згоди й політики; null — не задано (тоді в тексті — name). */
        public ?string $legalName = null,
        public PublicContacts $contacts = new PublicContacts,
        public ?string $city = null,
        public ?string $address = null,
        public AddressPrecision $addressPrecision = AddressPrecision::Exact,
        /** Координати — рядки numeric(9,6) з БД («50.450100»); обидві або жодної. */
        public ?string $lat = null,
        public ?string $lng = null,
        /** Версія рядка tenants для If-Match (арх. 7.1). */
        public int $version = 1,
    ) {}

    /** Назва для реквізитів у тексті згоди: юридична, а якщо її не задано — звичайна. */
    public function legalNameOrName(): string
    {
        return $this->legalName !== null && trim($this->legalName) !== '' ? $this->legalName : $this->name;
    }
}
