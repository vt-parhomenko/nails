<?php

namespace App\Modules\Billing\Data;

/**
 * Результат запису факту: id рядка usage_events і скільки кредитів списано. duplicate — такий (provider, external_id)
 * уже записано, нічого не списано вдруге.
 */
final readonly class RecordedUsage
{
    public function __construct(
        public string $usageEventId,
        public int $credits,
        public bool $duplicate,
    ) {}
}
