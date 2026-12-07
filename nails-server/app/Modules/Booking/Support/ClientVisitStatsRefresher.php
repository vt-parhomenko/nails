<?php

namespace App\Modules\Booking\Support;

use App\Modules\Clients\Actions\RecordClientVisitStats;
use App\Modules\Clients\Data\ClientVisitStats;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Лічильники візитів клієнта (арх. 4.5, 7.20) перераховуються з його записів у транзакції кожної зміни запису
 * (AppointmentSideEffects), склейки й роз'єднання: перерахунок, а не інкремент, тож лічильники не розходяться із
 * записами за будь-якого порядку змін. Рядок клієнта блокується після рядків записів (той самий порядок, що в
 * склейці й стиранні) і до рядка tenants (calendar_version++).
 */
final readonly class ClientVisitStatsRefresher
{
    public function __construct(private RecordClientVisitStats $record) {}

    /**
     * @param  list<string>  $clientIds
     */
    public function refresh(Connection $db, string $tenantId, array $clientIds): void
    {
        $clientIds = array_values(array_unique($clientIds));
        sort($clientIds);

        if ($clientIds === []) {
            return;
        }

        $rows = [];

        foreach ($db->select(<<<'SQL'
            select client_id,
                   count(*) filter (where status in ('pending', 'confirmed', 'completed', 'no_show')) as visits,
                   count(*) filter (where status = 'completed') as completed,
                   count(*) filter (where status = 'no_show') as no_show,
                   max(starts_at) filter (where status = 'completed') as last_visit_at
              from appointments
             where tenant_id = ? and client_id = any(?::uuid[])
             group by client_id
            SQL, [$tenantId, '{'.implode(',', $clientIds).'}']) as $row) {
            $rows[(string) $row->client_id] = $row;
        }

        foreach ($clientIds as $clientId) {
            $row = $rows[$clientId] ?? null;

            $this->record->handle($db, $tenantId, $clientId, $row === null ? new ClientVisitStats : new ClientVisitStats(
                visits: (int) $row->visits,
                completed: (int) $row->completed,
                noShows: (int) $row->no_show,
                lastVisitAt: $row->last_visit_at === null ? null : CarbonImmutable::parse((string) $row->last_visit_at),
            ));
        }
    }

    public function refreshForAppointment(Connection $db, string $tenantId, string $appointmentId): void
    {
        $clientId = $db->table('appointments')->where('tenant_id', $tenantId)->where('id', $appointmentId)->value('client_id');

        if (is_string($clientId)) {
            $this->refresh($db, $tenantId, [$clientId]);
        }
    }
}
