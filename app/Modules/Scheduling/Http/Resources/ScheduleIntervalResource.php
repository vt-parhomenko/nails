<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\ScheduleInterval;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Інтервал тижневого шаблону чи винятку розкладу (арх. 4.4): локальний час тенанта.
 *
 * @property-read ScheduleInterval $resource
 */
final class ScheduleIntervalResource extends JsonResource
{
    public function __construct(private readonly ScheduleInterval $interval)
    {
        parent::__construct($interval);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** День тижня ISO: 1 — понеділок … 7 — неділя; у винятку `null` — кожен день періоду. */
            'weekday' => $this->interval->weekday,
            /** Початок, `HH:MM` у часовому поясі тенанта. */
            'start' => $this->interval->start,
            /** Кінець, `HH:MM` (до `24:00`). */
            'end' => $this->interval->end,
            /** `work` — робочий час, `break` — перерва. */
            'kind' => $this->interval->kind,
        ];
    }

    /**
     * @param  list<ScheduleInterval>  $intervals
     * @return list<self>
     */
    public static function list(array $intervals): array
    {
        return array_map(static fn (ScheduleInterval $interval): self => new self($interval), $intervals);
    }
}
