<?php

namespace App\Modules\Booking\Actions;

use App\Modules\Booking\Support\ClientVisitStatsRefresher;
use Illuminate\Database\Connection;

/**
 * Записи одного клієнта переходять до іншого (склейка й роз'єднання клієнтів, арх. 4.5; викликає модуль Clients).
 *
 * Рядки записів блокуються (FOR UPDATE за id) раніше за рядки клієнтів — у тому самому порядку, що й у будь-якій зміні
 * запису (запис → клієнт → tenants), тож склейка не дає дедлоку з паралельною дією над записом. Час і статус запису
 * не змінюються, тож ні version, ні calendar_version не ростуть. Лічильники візитів обох клієнтів перераховуються.
 */
final readonly class MoveClientAppointments
{
    public function __construct(private ClientVisitStatsRefresher $visits) {}

    /**
     * @param  list<string>|null  $onlyIds  лише ці записи (роз'єднання повертає те, що забрала склейка); null — усі
     * @return list<string> id перенесених записів
     */
    public function handle(Connection $db, string $tenantId, string $fromClientId, string $toClientId, ?array $onlyIds = null): array
    {
        $query = $db->table('appointments')
            ->where('tenant_id', $tenantId)
            ->where('client_id', $fromClientId)
            ->orderBy('id')
            ->lockForUpdate();

        if ($onlyIds !== null) {
            if ($onlyIds === []) {
                $this->visits->refresh($db, $tenantId, [$fromClientId, $toClientId]);

                return [];
            }

            $query->whereIn('id', $onlyIds);
        }

        /** @var list<string> $ids */
        $ids = array_values(array_map('strval', $query->pluck('id')->all()));

        if ($ids !== []) {
            $db->table('appointments')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $ids)
                ->update(['client_id' => $toClientId, 'updated_at' => $db->raw('now()')]);
        }

        $this->visits->refresh($db, $tenantId, [$fromClientId, $toClientId]);

        return $ids;
    }
}
