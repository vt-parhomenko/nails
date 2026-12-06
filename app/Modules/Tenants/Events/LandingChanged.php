<?php

namespace App\Modules\Tenants\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Змінилося те, що лендінг показує без публікації (арх. 11.7): портфоліо (додано, змінено, видалено, переставлено,
 * фото оброблено) чи готове фото опублікованої обкладинки або аватара. Після коміту — purge лендінгу.
 */
final readonly class LandingChanged implements ShouldDispatchAfterCommit
{
    public function __construct(
        public string $tenantId,
        public string $slug,
    ) {}
}
