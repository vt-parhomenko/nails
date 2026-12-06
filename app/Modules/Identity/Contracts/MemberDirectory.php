<?php

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Data\Member;

/**
 * Хто діє в поточному запиті API майстра (арх. 3.2, правило 2): членство, яке middleware tenant.token або
 * tenant.manual поклало в TenantContext, з роллю й записом staff.
 */
interface MemberDirectory
{
    /**
     * Учасник поточного запиту або null, якщо актор — не членство (система, клієнт) чи контексту немає.
     */
    public function current(): ?Member;
}
