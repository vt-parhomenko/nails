<?php

namespace App\Modules\Scheduling\Http\Resources;

use App\Modules\Scheduling\Data\BookingRulesView;
use App\Modules\Scheduling\Enums\ConfirmationMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Загальні правила запису (GET/PUT /booking-rules, арх. 4.4, 7.4): діють на всі дати, крім перевизначеного періодами.
 *
 * @property-read BookingRulesView $resource
 */
final class BookingRulesResource extends JsonResource
{
    public function __construct(private readonly BookingRulesView $rules)
    {
        parent::__construct($rules);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $v = $this->rules->values;

        return [
            /** Мінімальний час до запису для клієнтів, хв. */
            'min_lead_minutes' => (int) $v['min_lead_minutes'],
            /** На скільки днів уперед клієнти бачать вікна. */
            'horizon_days' => (int) $v['horizon_days'],
            /** Крок сітки вікон, хв; `null` — вікна впритул. */
            'slot_step_minutes' => self::nullableInt($v['slot_step_minutes']),
            /** Перерва до запису для послуг без власної, хв. */
            'default_buffer_before_min' => (int) $v['default_buffer_before_min'],
            /** Перерва після запису для послуг без власної, хв. */
            'default_buffer_after_min' => (int) $v['default_buffer_after_min'],
            /** Ущільнення вікон для клієнтів. */
            'compaction_enabled' => (bool) $v['compaction_enabled'],
            /** Скільки вікон бачать клієнти з ущільненням. */
            'compaction_slots' => (int) $v['compaction_slots'],
            'confirmation_mode' => ConfirmationMode::from((string) $v['confirmation_mode']),
            /** «Будь-який вільний майстер» (студія). */
            'allow_any_staff' => (bool) $v['allow_any_staff'],
            /** Нагадування за день до візиту (з етапу 2). */
            'reminders_enabled' => (bool) $v['reminders_enabled'],
            /** Час нагадування, `HH:MM`. */
            'reminder_time' => (string) $v['reminder_time'],
            /** Зростає з кожною зміною. */
            'version' => $this->rules->version,
        ];
    }

    private static function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
