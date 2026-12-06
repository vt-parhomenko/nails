<?php

namespace App\Modules\Scheduling\Data;

use App\Modules\Scheduling\Enums\ConfirmationMode;

/**
 * Правила запису, що діють на дату (арх. 4.4, 6.1): дефолтний рядок, поверх якого накладено непорожні поля періоду,
 * що містить цю дату. Нагадування — завжди з дефолтного рядка.
 */
final readonly class EffectiveBookingRules
{
    public function __construct(
        public int $minLeadMinutes,
        public int $horizonDays,
        /** null — вікна впритул: крок = тривалість + буфери (арх. 6.2). */
        public ?int $slotStepMinutes,
        public int $defaultBufferBeforeMin,
        public int $defaultBufferAfterMin,
        public bool $compactionEnabled,
        public int $compactionSlots,
        public ConfirmationMode $confirmationMode,
        public bool $allowAnyStaff,
        public bool $remindersEnabled,
        /** 'HH:MM' у поясі тенанта. */
        public string $reminderTime,
        /** Період, з якого взято перевизначення; null — лише дефолт. */
        public ?string $periodId = null,
    ) {}

    /**
     * @param  array<string, int|bool|string|null>  $defaults  значення дефолтного рядка (BookingRuleFields::values)
     * @param  array<string, int|bool|string|null>  $overrides  непорожні значення періоду перекривають дефолт
     */
    public static function merge(array $defaults, array $overrides = [], ?string $periodId = null): self
    {
        $value = static fn (string $column): int|bool|string|null => $overrides[$column] ?? $defaults[$column] ?? null;
        $step = $value('slot_step_minutes');

        return new self(
            minLeadMinutes: (int) $value('min_lead_minutes'),
            horizonDays: (int) $value('horizon_days'),
            slotStepMinutes: $step === null ? null : (int) $step,
            defaultBufferBeforeMin: (int) $value('default_buffer_before_min'),
            defaultBufferAfterMin: (int) $value('default_buffer_after_min'),
            compactionEnabled: (bool) $value('compaction_enabled'),
            compactionSlots: (int) $value('compaction_slots'),
            confirmationMode: ConfirmationMode::from((string) $value('confirmation_mode')),
            allowAnyStaff: (bool) $value('allow_any_staff'),
            remindersEnabled: (bool) ($defaults['reminders_enabled'] ?? false),
            reminderTime: (string) ($defaults['reminder_time'] ?? '18:00'),
            periodId: $periodId,
        );
    }
}
