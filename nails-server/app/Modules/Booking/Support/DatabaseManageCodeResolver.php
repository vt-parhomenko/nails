<?php

namespace App\Modules\Booking\Support;

use App\Platform\Tenancy\Contracts\ManageCodeResolver;
use App\Platform\Tenancy\ResolvedManageCode;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;

/**
 * Запис за кодом посилання керування через SECURITY DEFINER-функцію appointment_by_manage_code() (арх. 5.3, 11.5;
 * задача 1.3.3).
 *
 * Викликається middleware tenant.manage_code ще до транзакції тенанта, тому окремим запитом на з'єднанні pgsql без
 * контексту. У запиті — лише SHA-256 коду (відкритого коду в БД немає), «зараз» — з годинника застосунку. Рядок, що не
 * може бути кодом, до БД не доходить.
 *
 * Без стану, тож звичайне (не scoped) зв'язування.
 */
final readonly class DatabaseManageCodeResolver implements ManageCodeResolver
{
    public function __construct(private DatabaseManager $db) {}

    public function resolve(string $code): ?ResolvedManageCode
    {
        if (! ManageCode::isValid($code)) {
            return null;
        }

        $row = $this->db->connection(TenantDb::CONNECTION)->selectOne(
            'select tenant_id, appointment_id from appointment_by_manage_code(?, ?)',
            [ManageCode::hash($code), AppointmentRows::moment(CarbonImmutable::now())],
        );

        $tenantId = is_object($row) ? ($row->tenant_id ?? null) : null;
        $appointmentId = is_object($row) ? ($row->appointment_id ?? null) : null;

        return is_string($tenantId) && is_string($appointmentId) ? new ResolvedManageCode($tenantId, $appointmentId) : null;
    }
}
