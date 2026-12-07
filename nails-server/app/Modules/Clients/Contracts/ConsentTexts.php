<?php

namespace App\Modules\Clients\Contracts;

use App\Modules\Clients\Data\RenderedConsent;

/**
 * Поточний текст згоди на обробку ПД для запису, відрендерений для тенанта (арх. 4.1, 15.2; задача 1.1.6).
 * Викликається в транзакції тенанта.
 */
interface ConsentTexts
{
    /**
     * Найновіша опублікована версія pd_consent мовою тенанта з його реквізитами або null, якщо ще нічого не
     * опубліковано (consent:publish).
     */
    public function currentForBooking(string $tenantId): ?RenderedConsent;
}
