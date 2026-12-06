<?php

namespace App\Platform\Tenancy\Jobs;

use Attribute;

/**
 * Позначка задачі без тенанта (арх. 3.2, правило 5): планувальник, міжтенантні звіти, health-check.
 * Така задача не отримує контексту тенанта, тож під nails_app бачить лише глобальні таблиці
 * та результати SECURITY DEFINER-функцій. Кожна queued-задача в App — або TenantJob, або #[SystemJob].
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class SystemJob {}
