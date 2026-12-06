<?php

namespace App\Modules\Booking\Actions;

use Illuminate\Database\Connection;

/**
 * ПД клієнта в його записах (client:erase, арх. 15.2; викликає модуль Clients): ім'я з форми замінюється позначкою,
 * телефон, коментар клієнта й нотатка майстра (там теж бувають ПД) прибираються. Час, послуги, суми й статуси
 * лишаються для статистики. Рядки записів блокуються раніше за рядки клієнтів (той самий порядок, що в змінах
 * записів), тож стирання не дає дедлоку з паралельною дією над записом.
 */
final class EraseClientAppointmentDetails
{
    /**
     * @param  list<string>  $clientIds
     * @return int скільки записів знеособлено
     */
    public function handle(Connection $db, string $tenantId, array $clientIds, string $erasedName): int
    {
        if ($clientIds === []) {
            return 0;
        }

        $ids = $db->table('appointments')
            ->where('tenant_id', $tenantId)
            ->whereIn('client_id', $clientIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        return $db->table('appointments')
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $ids)
            ->update([
                'client_name_snapshot' => $erasedName,
                'client_phone_snapshot' => null,
                'client_comment' => null,
                'staff_note' => null,
                'updated_at' => $db->raw('now()'),
            ]);
    }
}
