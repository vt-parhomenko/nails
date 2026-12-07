<?php

namespace App\Modules\Scheduling\Data;

/**
 * Версія тижневого шаблону майстра для API (арх. 4.4, 7.4): діє з valid_from до valid_to включно (null — безстроково).
 */
final readonly class WeeklyTemplateView
{
    /**
     * @param  list<ScheduleInterval>  $intervals  за днем тижня й часом
     */
    public function __construct(
        public string $id,
        public string $staffId,
        public string $validFrom,
        public ?string $validTo,
        public array $intervals,
    ) {}
}
