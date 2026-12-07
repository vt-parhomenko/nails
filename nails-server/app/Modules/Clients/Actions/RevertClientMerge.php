<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Booking\Actions\MoveClientAppointments;
use App\Modules\Clients\Exceptions\ClientMergeNotFound;
use App\Modules\Clients\Exceptions\ClientMergeRejected;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Modules\Clients\Support\MergeSnapshot;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use JsonException;
use stdClass;

/**
 * Роз'єднання клієнтів (POST /api/v1/client-merges/{id}/revert, арх. 4.5) за знімком склейки.
 *
 * - Склейка ще не роз'єднана; from досі склеєний саме з into і не стертий; into живий — інакше ClientMergeRejected.
 * - Записи, згоди, ідентичності й розмовні назви зі знімка, що досі належать into, повертаються до from (записи —
 *   першими, рядки клієнтів — після них, як у склейці). Створене вже після склейки лишається в into.
 * - Поля into повертаються до стану до склейки, якщо їх відтоді не змінювали; from знову живий (його рядок склейка
 *   не чіпала). Номер from, який тим часом отримав інший живий клієнт, — ClientMergeRejected (phone_taken).
 * - Лічильники візитів обох перераховуються; version++ обох, reverted_at, журнал client.merge_revert, ClientsChanged.
 */
final readonly class RevertClientMerge
{
    public function __construct(
        private MoveClientAppointments $appointments,
        private ClientSideEffects $effects,
    ) {}

    /**
     * @throws ClientMergeNotFound
     * @throws ClientMergeRejected
     */
    public function handle(Connection $db, string $tenantId, string $mergeId, ActorKind $actor, ?string $staffId, ?string $userId = null): void
    {
        $merge = $db->table('client_merges')->where('tenant_id', $tenantId)->where('id', $mergeId)->lockForUpdate()->first()
            ?? throw new ClientMergeNotFound($mergeId);

        if ($merge->reverted_at !== null) {
            throw new ClientMergeRejected(ClientMergeRejected::ALREADY_REVERTED);
        }

        [$fromClientId, $intoClientId] = [(string) $merge->from_client_id, (string) $merge->into_client_id];

        try {
            /** @var array<string, mixed> $data */
            $data = json_decode((string) $merge->snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = [];
        }

        $snapshot = MergeSnapshot::fromArray($data);

        // Перевірка до блокувань — щоб не блокувати записи даремно; остаточна — під FOR UPDATE нижче.
        self::assertRevertible($db->table('clients')->where('tenant_id', $tenantId)->whereIn('id', [$fromClientId, $intoClientId])->get()
            ->keyBy('id')->all(), $fromClientId, $intoClientId);

        $this->appointments->handle($db, $tenantId, $intoClientId, $fromClientId, $snapshot->appointmentIds);

        $rows = ClientRows::lockMany($db, $tenantId, [$fromClientId, $intoClientId]);
        self::assertRevertible($rows, $fromClientId, $intoClientId);

        $into = $rows[$intoClientId];
        $current = MergeSnapshot::intoFields($into);
        $restore = [];

        foreach (MergeSnapshot::FIELDS as $field) {
            if ($current[$field] === $snapshot->intoAfter[$field] && $snapshot->intoAfter[$field] !== $snapshot->intoBefore[$field]) {
                $restore[$field] = $snapshot->intoBefore[$field];
            }
        }

        // Блокування — цілком (CHECK clients_blocked_consistency): або повертаються всі три поля, або жодне.
        $blockFields = ['blocked_at', 'blocked_reason', 'blocked_by'];

        if (array_intersect_key($restore, array_flip($blockFields)) !== [] && ! self::sameBlock($current, $snapshot->intoAfter)) {
            $restore = array_diff_key($restore, array_flip($blockFields));
        } elseif (array_intersect_key($restore, array_flip($blockFields)) !== []) {
            foreach ($blockFields as $field) {
                $restore[$field] = $snapshot->intoBefore[$field];
            }
        }

        $db->table('clients')->where('tenant_id', $tenantId)->where('id', $intoClientId)->update([
            ...$restore,
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        try {
            $db->table('clients')->where('tenant_id', $tenantId)->where('id', $fromClientId)->update([
                'merged_into_id' => null,
                'version' => $db->raw('version + 1'),
                'updated_at' => $db->raw('now()'),
            ]);
        } catch (UniqueConstraintViolationException) {
            throw new ClientMergeRejected(ClientMergeRejected::PHONE_TAKEN, $fromClientId);
        }

        self::moveBack($db, 'client_consents', $tenantId, $intoClientId, $fromClientId, $snapshot->consentIds);
        self::moveBack($db, 'channel_identities', $tenantId, $intoClientId, $fromClientId, $snapshot->identityIds, touch: true);
        self::moveBack($db, 'client_aliases', $tenantId, $intoClientId, $fromClientId, $snapshot->aliasIds);

        $db->table('client_merges')->where('tenant_id', $tenantId)->where('id', $mergeId)->update([
            'reverted_at' => $db->raw('now()'),
            'reverted_by_staff_id' => $staffId,
        ]);

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $staffId,
            entityType: 'client',
            entityId: $fromClientId,
            operation: 'client.merge_revert',
            after: ['merge_id' => $mergeId, 'into_client_id' => $intoClientId, 'restored' => array_keys($restore)],
            versionAfter: (int) $rows[$fromClientId]->version + 1,
            userId: $userId,
        );

        $this->effects->changed($tenantId, [$fromClientId, $intoClientId]);
    }

    /**
     * @param  array<string, stdClass>  $rows
     *
     * @throws ClientMergeRejected
     */
    private static function assertRevertible(array $rows, string $fromClientId, string $intoClientId): void
    {
        $from = $rows[$fromClientId] ?? null;
        $into = $rows[$intoClientId] ?? null;

        if ($from === null || $into === null || $from->merged_into_id !== $intoClientId || $from->erased_at !== null || ! ClientRows::isLive($into)) {
            throw new ClientMergeRejected(ClientMergeRejected::CHANGED);
        }
    }

    /**
     * @param  array<string, string|null>  $current
     * @param  array<string, string|null>  $after
     */
    private static function sameBlock(array $current, array $after): bool
    {
        return $current['blocked_at'] === $after['blocked_at']
            && $current['blocked_reason'] === $after['blocked_reason']
            && $current['blocked_by'] === $after['blocked_by'];
    }

    /**
     * @param  list<string>  $ids
     */
    private static function moveBack(Connection $db, string $table, string $tenantId, string $intoClientId, string $fromClientId, array $ids, bool $touch = false): void
    {
        if ($ids === []) {
            return;
        }

        $db->table($table)
            ->where('tenant_id', $tenantId)
            ->where('client_id', $intoClientId)
            ->whereIn('id', $ids)
            ->update($touch ? ['client_id' => $fromClientId, 'updated_at' => $db->raw('now()')] : ['client_id' => $fromClientId]);
    }
}
