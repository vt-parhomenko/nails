<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\BookingRulesPeriodView;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Період з іншими правилами запису (GET/POST/PATCH /booking-rules/periods, арх. 4.4, 7.4). Поле `null` — «як
 * у загальних правилах».
 *
 * @property-read BookingRulesPeriodView $resource
 */
final class BookingRulesPeriodResource extends JsonResource
{
    public function __construct(private readonly BookingRulesPeriodView $period)
    {
        parent::__construct($period);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $v = $this->period->values;

        return [
            'id' => $this->period->id,
            /** @format date */
            'date_from' => $this->period->dateFrom,
            /**
             * Остання дата включно; `null` — безстроково.
             *
             * @format date
             */
            'date_to' => $this->period->dateTo,
            /** Мінімальний час до запису, хв; `null` — як у загальних правилах (так само для решти полів). */
            'min_lead_minutes' => self::nullableInt($v['min_lead_minutes']),
            /** Горизонт, днів: дату періоду клієнти бачать не раніше ніж за стільки днів. */
            'horizon_days' => self::nullableInt($v['horizon_days']),
            /** Крок сітки, хв; `null` — як у загальних правилах (зокрема «впритул»). */
            'slot_step_minutes' => self::nullableInt($v['slot_step_minutes']),
            'default_buffer_before_min' => self::nullableInt($v['default_buffer_before_min']),
            'default_buffer_after_min' => self::nullableInt($v['default_buffer_after_min']),
            'compaction_enabled' => self::nullableBool($v['compaction_enabled']),
            'compaction_slots' => self::nullableInt($v['compaction_slots']),
            /** `auto` чи `manual`. */
            'confirmation_mode' => $v['confirmation_mode'] === null ? null : ConfirmationMode::from((string) $v['confirmation_mode']),
            'allow_any_staff' => self::nullableBool($v['allow_any_staff']),
            /** Версія для заголовка `If-Match` у `PATCH`. */
            'version' => $this->period->version,
        ];
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private static function nullableBool(mixed $value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }
}
