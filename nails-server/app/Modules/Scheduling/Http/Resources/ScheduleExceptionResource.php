<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\ScheduleExceptionView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Виняток розкладу майстра (GET/POST/PATCH /staff/{id}/schedule/exceptions, арх. 4.4, 7.4).
 *
 * @property-read ScheduleExceptionView $resource
 */
final class ScheduleExceptionResource extends JsonResource
{
    public function __construct(private readonly ScheduleExceptionView $exception, private readonly string $timezone)
    {
        parent::__construct($exception);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->exception->id,
            'staff_id' => $this->exception->staffId,
            /** @format date */
            'date_from' => $this->exception->dateFrom,
            /**
             * Остання дата включно.
             *
             * @format date
             */
            'date_to' => $this->exception->dateTo,
            /** `day_off`, `replace`, `add_work` чи `add_break`. Пізніший виняток на ту саму дату має пріоритет. */
            'mode' => $this->exception->mode->value,
            'note' => $this->exception->note,
            /** `manual` — з застосунку, `agent` — з підтвердженого плану агента. */
            'source' => $this->exception->source->value,
            /** Інтервали за днем тижня (`null` — першим) і часом. */
            'intervals' => ScheduleIntervalResource::collection(ScheduleIntervalResource::list($this->exception->intervals)),
            /**
             * Коли створено: порядок пріоритету винятків на ту саму дату.
             *
             * @format date-time
             */
            'created_at' => $this->exception->createdAt->setTimezone($this->timezone)->toIso8601String(),
            /** Версія для заголовка `If-Match` у `PATCH`. */
            'version' => $this->exception->version,
        ];
    }
}
