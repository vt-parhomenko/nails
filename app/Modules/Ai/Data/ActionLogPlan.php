<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use Carbon\CarbonImmutable;

/**
 * План помічника, до якого належить рядок журналу дій (задача 1.6.6, арх. 8.5.6), і чи можна відкотити його зараз з
 * журналу (POST /agent/plans/{id}/undo): лише свій останній виконаний план, не старший за 24 год, не відкат і ще не
 * відкочений, з хоча б однією зворотною зміною. undoReason — чому ні (код), undoMessage — те саме для майстра.
 */
final readonly class ActionLogPlan
{
    public function __construct(
        public string $id,
        public ?string $title,
        public PlanOrigin $origin,
        public PlanStatus $status,
        public ?string $undoesPlanId,
        public ?string $revertedByPlanId,
        public bool $undoAvailable,
        public ?string $undoReason,
        public ?string $undoMessage,
        public ?CarbonImmutable $undoUntil,
    ) {}
}
