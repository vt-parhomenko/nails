<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\ClientVisitStats;
use Illuminate\Database\Connection;

/**
 * Лічильники візитів клієнта (visits_count, completed_visits_count, no_show_count, last_visit_at; арх. 4.5, 7.20).
 * Рахує їх модуль Booking зі своїх записів (Booking\Support\ClientVisitStatsRefresher) у транзакції зміни запису,
 * склейки чи роз'єднання. Похідні дані: version клієнта не росте (інакше If-Match картки клієнта застарівав би від
 * кожного запису), події немає. Рядок оновлюється, лише якщо щось змінилося.
 */
final class RecordClientVisitStats
{
    public function handle(Connection $db, string $tenantId, string $clientId, ClientVisitStats $stats): void
    {
        $lastVisitAt = $stats->lastVisitAt?->format('Y-m-d H:i:sP');

        $db->update(<<<'SQL'
            update clients
               set visits_count = ?, completed_visits_count = ?, no_show_count = ?, last_visit_at = ?::timestamptz
             where tenant_id = ? and id = ?
               and (visits_count, completed_visits_count, no_show_count, last_visit_at)
                   is distinct from (?, ?, ?, ?::timestamptz)
            SQL, [
            $stats->visits, $stats->completed, $stats->noShows, $lastVisitAt,
            $tenantId, $clientId,
            $stats->visits, $stats->completed, $stats->noShows, $lastVisitAt,
        ]);
    }
}
