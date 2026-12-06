<?php

namespace App\Modules\Booking\Data;

use App\Modules\Catalog\Data\ServiceDetails;
use App\Modules\Clients\Data\RenderedConsent;
use App\Modules\Scheduling\Data\BookingWindow;
use App\Modules\Tenants\Data\AccentTokens;
use App\Modules\Tenants\Data\StaffMember;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\TenantMode;

/**
 * Дані сторінки запису /{slug}/book (арх. 11.4, 7.5 «Bootstrap»; задачі 1.1.7, 1.3.2): усе, що острівець отримує
 * JSON-ом у HTML, плюс текст згоди для діалогу. Однакові для всіх відвідувачів — сторінка кешується на edge (арх. 11.3).
 */
final readonly class BookingPage
{
    /**
     * @param  list<ServiceDetails>  $services  основні послуги й комбо, на які клієнт може записатися сам і які виконує
     *                                          хоча б один майстер з онлайн-записом
     * @param  list<StaffMember>  $staff  активні майстри, що приймають онлайн-запис і виконують хоча б одну з $services
     * @param  list<ServiceDetails>  $addons  додаткові послуги, які клієнт може обрати сам хоча б до однієї з $services
     * @param  array<string, list<string>>  $addonIds  послуга → її додаткові з $addons (порядок service_addons)
     * @param  array<string, list<StaffOffer>>  $offers  майстер → послуги й додаткові, які він виконує, з його цінами
     */
    public function __construct(
        public TenantProfile $tenant,
        public array $services,
        public array $staff,
        public ?BookingWindow $window,
        public ?RenderedConsent $consent,
        /** Акцент опублікованого лендінгу (арх. 11.7, задача 1.3.1). */
        public AccentTokens $accent,
        public array $addons = [],
        public array $addonIds = [],
        public array $offers = [],
    ) {}

    /**
     * Чи можна записатися онлайн: є послуга, майстер, правила й опублікований текст згоди. Інакше сторінка
     * показує «зв'яжіться з майстром» і контакти (запит на запис однаково отримав би 422).
     */
    public function isBookable(): bool
    {
        return $this->services !== [] && $this->staff !== [] && $this->window !== null && $this->consent !== null;
    }

    /**
     * Чи пропонувати «будь-якого вільного майстра» (арх. 6.4, 11.6): студія з кількома майстрами онлайн і
     * allow_any_staff у загальних правилах. Періоди правил діють у вікнах: на датах, де «будь-якого» вимкнено, вікон
     * для нього немає, а якщо його вимкнено на всьому запитаному проміжку — сервер відповідає 422 «Оберіть майстра».
     */
    public function offersAnyStaff(): bool
    {
        return $this->tenant->mode === TenantMode::Studio && count($this->staff) > 1 && $this->window !== null && $this->window->allowAnyStaff;
    }
}
