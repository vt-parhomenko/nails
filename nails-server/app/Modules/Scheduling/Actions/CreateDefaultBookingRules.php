<?php

namespace App\Modules\Scheduling\Actions;

use App\Modules\Scheduling\Enums\ConfirmationMode;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Дефолтний рядок booking_rules нового тенанта (арх. 4.4, 4.12). Значень за замовчуванням у БД немає
 * (у рядку періоду NULL означає «успадкувати»), а CHECK booking_rules_default_complete вимагає заповнити все,
 * крім slot_step_minutes. Тому стартові значення — тут; майстер змінює їх в API правил (задача 1.2.3).
 *
 * Стартові значення — припущення [П] (арх. 4.12, «Як реалізовано в задачі 1.1.4»).
 */
final class CreateDefaultBookingRules
{
    /** Мінімальний час до запису для клієнта. */
    public const int MIN_LEAD_MINUTES = 120;

    /** На скільки днів уперед клієнт бачить вікна. */
    public const int HORIZON_DAYS = 60;

    /** NULL — вікна йдуть впритул одне до одного: крок = тривалість + буфери (арх. 6.2). */
    public const ?int SLOT_STEP_MINUTES = null;

    public const int BUFFER_BEFORE_MIN = 0;

    public const int BUFFER_AFTER_MIN = 0;

    /** Ущільнення: N вікон, найближчих до наявних записів (ТЗ, арх. 6.2). */
    public const bool COMPACTION_ENABLED = true;

    public const int COMPACTION_SLOTS = 3;

    public const ConfirmationMode CONFIRMATION_MODE = ConfirmationMode::Auto;

    public const bool REMINDERS_ENABLED = true;

    public const string REMINDER_TIME = '18:00:00';

    /** «Будь-який вільний майстер» — лише для студії, вмикає власник (арх. 6.4). */
    public const bool ALLOW_ANY_STAFF = false;

    public function handle(Connection $db, string $tenantId): string
    {
        $id = (string) Str::uuid7();

        $db->table('booking_rules')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'date_from' => null,
            'date_to' => null,
            'min_lead_minutes' => self::MIN_LEAD_MINUTES,
            'horizon_days' => self::HORIZON_DAYS,
            'slot_step_minutes' => self::SLOT_STEP_MINUTES,
            'default_buffer_before_min' => self::BUFFER_BEFORE_MIN,
            'default_buffer_after_min' => self::BUFFER_AFTER_MIN,
            'compaction_enabled' => self::COMPACTION_ENABLED,
            'compaction_slots' => self::COMPACTION_SLOTS,
            'confirmation_mode' => self::CONFIRMATION_MODE->value,
            'reminders_enabled' => self::REMINDERS_ENABLED,
            'reminder_time' => self::REMINDER_TIME,
            'allow_any_staff' => self::ALLOW_ANY_STAFF,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        return $id;
    }
}
