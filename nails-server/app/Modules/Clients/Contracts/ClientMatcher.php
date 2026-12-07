<?php

namespace App\Modules\Clients\Contracts;

use App\Modules\Clients\Data\ClientMatch;
use App\Modules\Clients\Data\ClientMatchQuery;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;

/**
 * Пошук клієнтки для агента майстра (find_clients, арх. 8.5.5; задача 1.5.5) поверх пошуку API клієнтів (ClientViews,
 * 7.20): нормалізація, транслітерація латиниці («Lena» → «лена»), форми імені з name_variants, розмовні назви, описки,
 * цифри телефону; фільтри «вже була» і «з такою послугою»; ранжування 0,6 × схожість + 0,25 × давність візиту +
 * 0,15 × частота [П], закріплена майстром розмовна назва — першою. Лише живі клієнти, яких бачить учасник
 * (VisibleToActor). Викликається в транзакції тенанта (RLS).
 */
interface ClientMatcher
{
    /**
     * @return list<ClientMatch> найкращі першими, щонайбільше $query->limit
     */
    public function match(Member $member, ClientMatchQuery $query, CarbonImmutable $now): array;
}
