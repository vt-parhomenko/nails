<?php

namespace App\Modules\Billing\Contracts;

use App\Modules\Billing\Data\UsageShares;
use App\Modules\Billing\Data\UsageSummary;
use Carbon\CarbonImmutable;

/**
 * Кредити тенанта для застосунку й звітів майстру (арх. 8.9, 9.5): лише відсотки, без сум. Викликається в транзакції
 * тенанта (RLS) і нічого не змінює.
 */
interface CreditUsage
{
    /** Залишок і стан на момент $now (GET /api/v1/usage). */
    public function summary(string $tenantId, CarbonImmutable $now): UsageSummary;

    /** Залишок і частки витрат за період (Y-m-01) або null, якщо за період нічого не нараховано. */
    public function shares(string $tenantId, string $period): ?UsageShares;
}
