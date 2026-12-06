<?php

namespace App\Modules\Tenants\Contracts;

use App\Modules\Tenants\Data\AccentTokens;

/**
 * Лендінг тенанта для інших модулів (арх. 3.2, правило 2): токени акценту опублікованого лендінгу — їх підставляють
 * сторінка запису й Mini App (арх. 11.2, 11.7). Викликається в транзакції тенанта.
 */
interface LandingDirectory
{
    /** Акцент опублікованого лендінгу; до першої публікації — типовий (фіолетовий). */
    public function accent(string $tenantId): AccentTokens;
}
