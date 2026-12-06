<?php

namespace App\Modules\Booking\Console;

use App\Modules\Booking\Actions\AutocompleteAppointments;
use App\Modules\Booking\Actions\FlagOverduePendingAppointments;
use App\Modules\Booking\Jobs\AutocompleteTenantAppointments;
use App\Modules\Booking\Jobs\FlagTenantOverduePending;
use App\Modules\Booking\Support\AppointmentRows;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\DatabaseManager;
use stdClass;

/**
 * appointments:autocomplete — щогодинна задача планувальника (арх. 9.5): записи confirmed через 12 год після кінця
 * стають completed, а про записи, що понад 2 год чекають рішення, майстру йде нагадування (без автовідхилення).
 *
 * Команда системна, без контексту тенанта: кандидатів між тенантами дають вузькі SECURITY DEFINER-функції
 * appointments_to_autocomplete() і pending_appointments_overdue() (лише tenant_id і id, арх. 5.3), а саму роботу —
 * по задачі на тенант (TenantJob, транзакція тенанта з RLS, арх. 5.5). Пакет обмежено BATCH: решта — наступного
 * запуску.
 */
final class AutocompleteAppointmentsCommand extends Command
{
    /** Найбільше записів кожного виду за один запуск. */
    public const int BATCH = 2000;

    /** Найбільше записів в одній задачі тенанта. */
    public const int CHUNK = 200;

    protected $signature = 'appointments:autocomplete';

    protected $description = 'Complete confirmed appointments 12 hours after their end and remind about pending ones older than 2 hours';

    public function handle(DatabaseManager $db, Dispatcher $bus): int
    {
        $now = CarbonImmutable::now();
        $connection = $db->connection(TenantDb::CONNECTION);

        $due = $connection->select(
            'select tenant_id, id from appointments_to_autocomplete(?::timestamptz, ?)',
            [AppointmentRows::moment($now->subHours(AutocompleteAppointments::COMPLETE_AFTER_HOURS)), self::BATCH],
        );
        $overdue = $connection->select(
            'select tenant_id, id from pending_appointments_overdue(?::timestamptz, ?)',
            [AppointmentRows::moment($now->subHours(FlagOverduePendingAppointments::OVERDUE_AFTER_HOURS)), self::BATCH],
        );

        foreach (self::byTenant($due) as $tenantId => $ids) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $bus->dispatch(new AutocompleteTenantAppointments($tenantId, $chunk));
            }
        }

        foreach (self::byTenant($overdue) as $tenantId => $ids) {
            foreach (array_chunk($ids, self::CHUNK) as $chunk) {
                $bus->dispatch(new FlagTenantOverduePending($tenantId, $chunk));
            }
        }

        $this->info(sprintf('Queued: %d to complete, %d pending reminders.', count($due), count($overdue)));

        return self::SUCCESS;
    }

    /**
     * @param  array<int, object>  $rows
     * @return array<string, list<string>>
     */
    private static function byTenant(array $rows): array
    {
        $result = [];

        foreach ($rows as $row) {
            if ($row instanceof stdClass) {
                $result[(string) $row->tenant_id][] = (string) $row->id;
            }
        }

        return $result;
    }
}
