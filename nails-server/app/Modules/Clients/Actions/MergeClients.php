<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Booking\Actions\MoveClientAppointments;
use App\Modules\Clients\Enums\MergeReason;
use App\Modules\Clients\Exceptions\ClientMergeRejected;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Modules\Clients\Support\MergeSnapshot;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use stdClass;

/**
 * Склейка клієнтів (POST /api/v1/clients/merge, арх. 4.5): клієнт from стає частиною into. Вручну — майстер; за
 * підтвердженим телефоном каналу — IdentityResolver етапу 2 (reason = verified_phone).
 *
 * 1. Записи from переходять до into (Booking\Actions\MoveClientAppointments: рядки записів блокуються першими, потім —
 *    рядки клієнтів у порядку id, як у будь-якій зміні запису) і перераховуються лічильники візитів обох.
 * 2. from отримує merged_into_id і більше не показується; його рядок лишається як був — для роз'єднання.
 * 3. into зберігає своє ім'я, а порожнє бере з from: телефон (з джерелом і підтвердженням), улюбленого майстра;
 *    нотатки from дописуються; блокування from переходить на into (чорний список діє після склейки, 4.5, правило 5).
 * 4. Згоди, ідентичності каналів і розмовні назви from переходять до into (назва, яка в into вже є, лишається на from).
 * 5. client_merges.snapshot — стан полів into до й після та id усього перенесеного: за ним RevertClientMerge повертає
 *    стан до склейки. Журнал client.merge — без ПД; ClientsChanged.
 */
final readonly class MergeClients
{
    public function __construct(
        private MoveClientAppointments $appointments,
        private ClientSideEffects $effects,
    ) {}

    /**
     * @return string id склейки (client_merges)
     *
     * @throws ClientNotFound
     * @throws ClientMergeRejected
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $fromClientId,
        string $intoClientId,
        MergeReason $reason,
        ActorKind $actor,
        ?string $staffId,
        ?string $userId = null,
    ): string {
        if ($fromClientId === $intoClientId) {
            throw new ClientMergeRejected(ClientMergeRejected::SAME_CLIENT);
        }

        // Перевірка до блокувань — щоб не блокувати записи даремно; остаточна — під FOR UPDATE нижче.
        self::assertLive($db->table('clients')->where('tenant_id', $tenantId)->whereIn('id', [$fromClientId, $intoClientId])->get()
            ->keyBy('id')->all(), $fromClientId, $intoClientId);

        $appointmentIds = $this->appointments->handle($db, $tenantId, $fromClientId, $intoClientId);

        $rows = ClientRows::lockMany($db, $tenantId, [$fromClientId, $intoClientId]);
        self::assertLive($rows, $fromClientId, $intoClientId);

        [$from, $into] = [$rows[$fromClientId], $rows[$intoClientId]];
        $intoBefore = MergeSnapshot::intoFields($into);
        $intoAfter = MergeSnapshot::merged($intoBefore, MergeSnapshot::intoFields($from));

        // Спершу from стає склеєним: лише тоді його телефон звільняє clients_phone_unique для into.
        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $fromClientId)->update([
            'merged_into_id' => $intoClientId,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $intoClientId)->update([
            ...$intoAfter,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        $consentIds = self::moveIds($db, 'client_consents', $tenantId, $fromClientId, $intoClientId);
        $identityIds = self::moveIds($db, 'channel_identities', $tenantId, $fromClientId, $intoClientId, touch: true);
        $aliasIds = array_values(array_map(static fn (stdClass $row): string => (string) $row->id, $db->select(<<<'SQL'
            update client_aliases a set client_id = ?
             where a.tenant_id = ? and a.client_id = ?
               and not exists (select 1 from client_aliases b
                                where b.tenant_id = a.tenant_id and b.client_id = ? and b.alias_normalized = a.alias_normalized)
            returning a.id
            SQL, [$intoClientId, $tenantId, $fromClientId, $intoClientId])));

        $mergeId = (string) Str::uuid7();

        $db->table('client_merges')->insert([
            'id' => $mergeId,
            'tenant_id' => $tenantId,
            'from_client_id' => $fromClientId,
            'into_client_id' => $intoClientId,
            'reason' => $reason->value,
            'snapshot' => json_encode(new MergeSnapshot($intoBefore, $intoAfter, $appointmentIds, $consentIds, $identityIds, $aliasIds),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'performed_by_type' => $actor->value,
            'performed_by_staff_id' => $staffId,
            'created_at' => $db->raw('now()'),
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'client',
            entityId: $intoClientId,
            operation: 'client.merge',
            after: [
                'merge_id' => $mergeId,
                'from_client_id' => $fromClientId,
                'reason' => $reason->value,
                'appointments' => count($appointmentIds),
                'blocked' => $intoAfter['blocked_at'] !== null,
            ],
            versionAfter: (int) $into->version + 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$fromClientId, $intoClientId]);

        return $mergeId;
    }

    /**
     * @param  array<string, stdClass>  $rows
     *
     * @throws ClientNotFound
     * @throws ClientMergeRejected
     */
    private static function assertLive(array $rows, string $fromClientId, string $intoClientId): void
    {
        foreach ([$fromClientId, $intoClientId] as $clientId) {
            $row = $rows[$clientId] ?? throw new ClientNotFound($clientId);

            if (! ClientRows::isLive($row)) {
                throw new ClientMergeRejected(ClientMergeRejected::NOT_LIVE, $clientId);
            }
        }
    }

    /**
     * Рядки таблиці клієнта from переходять до into.
     *
     * @return list<string> id перенесених рядків
     */
    private static function moveIds(Connection $db, string $table, string $tenantId, string $fromClientId, string $intoClientId, bool $touch = false): array
    {
        $touched = $touch ? ', updated_at = now()' : '';

        return array_values(array_map(static fn (stdClass $row): string => (string) $row->id, $db->select(
            "update {$table} as t set client_id = ?{$touched} where t.tenant_id = ? and t.client_id = ? returning t.id",
            [$intoClientId, $tenantId, $fromClientId],
        )));
    }
}
