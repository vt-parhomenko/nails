<?php

namespace App\Modules\Ai\Enums;

/**
 * Тип пункту плану (action_items.type, арх. 4.4, 8.5.3): яка доменна дія виконає пункт після підтвердження.
 */
enum PlanItemType: string
{
    case CreateAppointment = 'create_appointment';
    case CancelAppointment = 'cancel_appointment';
    case RescheduleAppointment = 'reschedule_appointment';
    case SetScheduleOverride = 'set_schedule_override';
    case SetWeeklyTemplate = 'set_weekly_template';
    case SetDayOff = 'set_day_off';
    case BlockTime = 'block_time';
    case CreateClient = 'create_client';
    case BlockClient = 'block_client';
    case SendBroadcast = 'send_broadcast';
    case Undo = 'undo';

    /** Пункт змінює розклад майстра: PlanExecutor бере ексклюзивний lock розкладу (арх. 6.5). */
    public function changesSchedule(): bool
    {
        return in_array($this, [self::SetScheduleOverride, self::SetWeeklyTemplate, self::SetDayOff, self::BlockTime], true);
    }
}
