<?php

namespace App\Modules\Ai\Plan;

use App\Platform\Audit\LoggedChange;

/**
 * Зворотна операція рядка action_log, який пише пункт плану агента (арх. 8.5.6; задача 1.5.6) — action_log.inverse.
 * Відкат — доменні дії через ті самі Actions, сирі рядки не відновлюються; version_after — для виявлення конфлікту:
 * - запис створено → скасувати з причиною undo, якщо версія та сама;
 * - запис скасовано → RestoreAppointment за цим рядком журналу (попередній статус, ≤ 24 год, вільний слот);
 * - запис перенесено → повернути на старий час (і майстра), якщо версія та сама;
 * - виняток розкладу створено → видалити його, якщо версія та сама;
 * - клієнтку заблоковано → розблокувати.
 * Решта (нова клієнтка, тижневий шаблон, розблокування, ручні повідомлення) — незворотні (null).
 */
final class Inverses
{
    /**
     * @return array<string, mixed>|null
     */
    public static function for(LoggedChange $change): ?array
    {
        return match ($change->operation) {
            'appointment.create' => ['op' => 'appointment.cancel', 'appointment_id' => $change->entityId, 'version' => $change->versionAfter],
            'appointment.cancel' => ['op' => 'appointment.restore', 'appointment_id' => $change->entityId, 'cancel_log_id' => $change->id],
            'appointment.reschedule' => is_string($change->before['starts_at'] ?? null) ? [
                'op' => 'appointment.reschedule',
                'appointment_id' => $change->entityId,
                'start' => $change->before['starts_at'],
                'staff_id' => is_string($change->before['staff_id'] ?? null) ? $change->before['staff_id'] : null,
                'version' => $change->versionAfter,
            ] : null,
            'schedule_exception.create' => [
                'op' => 'schedule_exception.delete',
                'exception_id' => $change->entityId,
                'staff_id' => (string) ($change->after['staff_id'] ?? ''),
                'date' => (string) ($change->after['date_from'] ?? ''),
                'version' => $change->versionAfter,
            ],
            'client.block' => ['op' => 'client.unblock', 'client_id' => $change->entityId],
            default => null,
        };
    }
}
