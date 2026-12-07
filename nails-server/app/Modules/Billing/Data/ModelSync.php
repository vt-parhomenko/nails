<?php

namespace App\Modules\Billing\Data;

/**
 * Підсумок openrouter:sync-models: нові моделі, змінені (ціни, параметри, ZDR) і ті, що зникли з каталогу (listed = false).
 */
final readonly class ModelSync
{
    public function __construct(
        public int $inserted,
        public int $updated,
        public int $unlisted,
        public int $total,
    ) {}
}
