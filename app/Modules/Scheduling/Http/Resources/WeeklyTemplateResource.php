<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\WeeklyTemplateView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Версія тижневого шаблону майстра (GET/PUT /staff/{id}/schedule/templates, арх. 4.4, 7.4).
 *
 * @property-read WeeklyTemplateView $resource
 */
final class WeeklyTemplateResource extends JsonResource
{
    public function __construct(private readonly WeeklyTemplateView $template)
    {
        parent::__construct($template);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->template->id,
            /**
             * Перша дата дії.
             *
             * @format date
             */
            'valid_from' => $this->template->validFrom,
            /**
             * Остання дата дії включно; `null` — безстроково.
             *
             * @format date
             */
            'valid_to' => $this->template->validTo,
            /** Робочий час і перерви за днем тижня й часом; день без інтервалів — вихідний. */
            'intervals' => ScheduleIntervalResource::collection(ScheduleIntervalResource::list($this->template->intervals)),
        ];
    }
}
