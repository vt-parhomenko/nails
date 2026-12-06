<?php

namespace App\Modules\Booking\Data;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Data\RenderedConsent;
use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Tenants\Data\AccentTokens;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;

/**
 * Дані сторінки запису /{slug}/book (арх. 11.4, 7.5 «Bootstrap»; задача 1.1.7): усе, що острівець отримує JSON-ом
 * у HTML, плюс текст згоди для діалогу. Однакові для всіх відвідувачів — сторінка кешується на edge (арх. 11.3).
 */
final readonly class BookingPage
{
    /**
     * @param  list<ServiceDetails>  $services  послуги, на які клієнт може записатися сам
     * @param  list<StaffMember>  $staff  активні майстри, що приймають онлайн-запис
     */
    public function __construct(
        public TenantProfile $tenant,
        public array $services,
        public array $staff,
        public ?BookingWindow $window,
        public ?RenderedConsent $consent,
        /** Акцент опублікованого лендінгу (арх. 11.7, задача 1.3.1). */
        public AccentTokens $accent,
    ) {}

    /**
     * Чи можна записатися онлайн: є послуга, майстер, правила й опублікований текст згоди. Інакше сторінка
     * показує «зв'яжіться з майстром» і контакти (запит на запис однаково отримав би 422).
     */
    public function isBookable(): bool
    {
        return $this->services !== [] && $this->staff !== [] && $this->window !== null && $this->consent !== null;
    }
}
