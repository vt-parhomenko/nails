<?php

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Booking\Enums\AppointmentEventType;
use App\Modules\Booking\Events\AppointmentChanged;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use App\Platform\Audit\ActionLog;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Що пише кожна зміна запису наприкінці своєї транзакції (арх. 4.6, 6.5, 8.5.6): подію історії appointment_events,
 * рядок action_log зі станом до й після та version_after, лічильники візитів клієнта (1.2.6), calendar_version++
 * (якщо зміна видна в календарі чи вікнах) і доменну подію AppointmentChanged після коміту. Усе — на з'єднанні викликача, тож комітиться разом зі
 * зміною, а відкат (4xx) скасовує й подію.
 */
final readonly class AppointmentSideEffects
{
    public function __construct(
        private BumpCalendarVersion $calendarVersion,
        private Dispatcher $events,
        private ClientVisitStatsRefresher $clientVisits,
    ) {}

    /**
     * @param  array<string, mixed>  $eventData  дані події історії (без ПД)
     * @param  array<string, mixed>|null  $before  стан до зміни (лише змінені поля)
     * @param  array<string, mixed>  $after  стан після зміни
     * @param  list<string>  $staffIds  майстри, чий календар змінився
     * @param  list<string>  $dates  зачеплені локальні дати Y-m-d
     * @return int|null нова calendar_version або null, якщо зміна календаря не зачіпає
     */
    public function changed(
        Connection $db,
        string $tenantId,
        string $appointmentId,
        AppointmentEventType $type,
        string $operation,
        AppointmentActor $actor,
        array $eventData,
        ?array $before,
        array $after,
        int $versionAfter,
        array $staffIds,
        array $dates,
        bool $affectsCalendar = true,
    ): ?int {
        $db->table('appointment_events')->insert([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'appointment_id' => $appointmentId,
            'event' => $type->value,
            'actor_type' => $actor->kind->value,
            'actor_id' => $actor->id,
            'data' => json_encode((object) $eventData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'created_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor->kind,
            $actor->id,
            entityType: 'appointment',
            entityId: $appointmentId,
            operation: $operation,
            before: $before,
            after: $after,
            versionAfter: $versionAfter,
            userId: $actor->userId,
        );

        // Лічильники візитів клієнта (арх. 7.20): статус, клієнт чи сам запис могли змінитися; нотатка й сума — ні.
        if ($type !== AppointmentEventType::Updated) {
            $this->clientVisits->refreshForAppointment($db, $tenantId, $appointmentId);
        }

        // Наприкінці: рядок тенанта блокується до коміту, тож якнайкоротше (BumpCalendarVersion).
        $calendarVersion = $affectsCalendar ? $this->calendarVersion->handle($db, $tenantId) : null;

        $staffIds = array_values(array_unique($staffIds));
        $dates = array_values(array_unique($dates));
        sort($dates);

        $this->events->dispatch(new AppointmentChanged($tenantId, $appointmentId, $type, $actor->kind, $staffIds, $dates));

        return $calendarVersion;
    }
}
