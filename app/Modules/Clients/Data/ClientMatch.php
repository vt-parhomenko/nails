<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\ClientMatchType;

/**
 * Кандидат пошуку клієнтки агентом (ClientMatcher, арх. 8.5.5): картка, чим збігся, чи це розмовна назва, яку майстер
 * сам закріпив (тоді кандидат обраний заздалегідь, але поруч видно інших), і ранг 0,6 × схожість + 0,25 × давність +
 * 0,15 × частота [П] (+1 закріпленій назві).
 */
final readonly class ClientMatch
{
    public function __construct(
        public ClientView $client,
        public ClientMatchType $matchType,
        public bool $pinned,
        public float $similarity,
        public float $score,
    ) {}
}
