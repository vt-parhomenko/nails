<?php

namespace App\Modules\Notifications\Enums;

/**
 * Вид сповіщення майстру (staff_notifications.type, арх. 9.3). Тихий push refresh у стрічку не пишеться, тож його тут
 * немає. Push FCM за видами (пріоритет, канал Android, дії) — задача 1.4.6.
 */
enum StaffNotificationType: string
{
    case AppointmentCreated = 'appointment.created';
    case AppointmentPending = 'appointment.pending';
    case AppointmentCancelledByClient = 'appointment.cancelled_by_client';
    case AppointmentRescheduledByClient = 'appointment.rescheduled_by_client';
    case AppointmentPendingOverdue = 'appointment.pending_overdue';
    case InboxAttention = 'inbox.attention';
    case SecurityIncident = 'security.incident';
    case AgentPlanReady = 'agent.plan_ready';
    case ChannelProblem = 'channel.problem';
    case CreditsLow = 'credits.low';
    case RemindersSkipped = 'reminders.skipped';
    case UsageReport = 'usage.report';
}
