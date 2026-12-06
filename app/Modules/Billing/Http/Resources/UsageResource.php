<?php

namespace App\Modules\Billing\Http\Resources;

use App\Modules\Billing\Data\UsageSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * GET /api/v1/usage (арх. 7.4): лише відсотки й стан, без сум (арх. 8.9).
 *
 * @property-read UsageSummary $resource
 */
final class UsageResource extends JsonResource
{
    public function __construct(private readonly UsageSummary $summary)
    {
        parent::__construct($summary);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Залишок кредитів поточного місяця, 0–100 %. */
            'remaining_percent' => $this->summary->remainingPercent,
            /** `ok`, `low` (≤ 20 %), `critical` (≤ 5 %) або `exhausted` (платні операції зупинено). */
            'state' => $this->summary->state->value,
            /**
             * Останній день поточного місяця (за Києвом): наступного дня залишок згорає й нараховується новий обсяг.
             *
             * @format date
             */
            'period_ends_on' => $this->summary->periodEndsOn,
            /** Денний ліміт AI вичерпано: голосовий помічник недоступний до 00:00 за Києвом. */
            'ai_daily_limit_reached' => $this->summary->aiDailyLimitReached,
        ];
    }
}
