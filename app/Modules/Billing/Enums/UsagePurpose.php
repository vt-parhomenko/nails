<?php

namespace App\Modules\Billing\Enums;

/**
 * Для чого витрачено (usage_events.purpose, арх. 4.9). client_agent додатково обмежено часткою денного ліміту AI
 * (credit_allowances.client_agent_share, арх. 8.9). other — інші платні послуги (usage_kind = other).
 */
enum UsagePurpose: string
{
    case MasterAgent = 'master_agent';
    case ClientAgent = 'client_agent';
    case Guard = 'guard';
    case Stt = 'stt';
    case Draft = 'draft';
    case Reminder = 'reminder';
    case Broadcast = 'broadcast';
    case Notification = 'notification';
    case StaffReply = 'staff_reply';
    case Other = 'other';
}
