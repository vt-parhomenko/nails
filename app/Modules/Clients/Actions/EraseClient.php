<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Ai\Actions\EraseClientAiData;
use App\Modules\Booking\Actions\EraseClientAppointmentDetails;
use App\Modules\Clients\Data\ChannelIdentityView;
use App\Modules\Clients\Data\ErasedClient;
use App\Modules\Clients\Exceptions\ClientNotErasable;
use App\Modules\Clients\Exceptions\ClientNotFound;
use App\Modules\Clients\Support\ClientRows;
use App\Modules\Clients\Support\ClientSideEffects;
use App\Modules\Messaging\Actions\EraseIdentityConversations;
use App\Modules\Tenants\Actions\BumpCalendarVersion;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Стирання ПД клієнта на його запит (client:erase, арх. 9.6, 15.2). Клієнт не видаляється, а знеособлюється:
 * агреговані записи (час, послуги, суми, статуси) лишаються для статистики. Стирається сам клієнт і всі склеєні
 * з ним (їхні рядки зберігають ПД для роз'єднання); склеєного клієнта стирати окремо не можна — лише того, у кого
 * його склеєно.
 *
 * Що прибирається, у транзакції тенанта під nails_app (RLS):
 * - записи: ім'я з форми → позначка, телефон, коментар клієнта, нотатка майстра (Booking, рядки записів блокуються
 *   першими, як у склейці);
 * - клієнти: ім'я → позначка, телефон і його підтвердження, нотатки, причина блокування; erased_at;
 * - розмовні назви — видаляються; ідентичності каналів — відв'язуються (unlinked), профіль, телефон з джерелом і
 *   підтвердженням і зовнішній id стираються; повідомлення їхніх розмов (текст, вкладення, контакт, розшифровка) і сирі
 *   вхідні події — Messaging\Actions\EraseIdentityConversations (задача 2.1.1);
 * - згоди — усічений IP і хеш User-Agent (сам факт згоди з документом і версією лишається);
 * - знімки склейок — поля карток;
 * - append-only action_log і appointment_events — scrub_client_pii() (арх. 5.3);
 * - збережені відповіді idempotency_keys, де є клієнт (відповідь POST /appointments містить ім'я й телефон);
 * - AI-таблиці (Ai\Actions\EraseClientAiData, до знеособлення клієнта — функція бере його ім'я й телефон): ходи
 *   агента, де модель чи майстер бачили клієнта, їхні кроки й сирі запити, голосові входи з аудіо, плани й пункти,
 *   правки майстра.
 *
 * Далі action_log client.erase (актор — оператор), calendar_version++ (імена в календарі змінилися) і ClientsChanged.
 * Повторний запуск безпечний.
 */
final readonly class EraseClient
{
    public function __construct(
        private EraseClientAppointmentDetails $appointments,
        private EraseClientAiData $ai,
        private EraseIdentityConversations $conversations,
        private BumpCalendarVersion $calendarVersion,
        private ClientSideEffects $effects,
    ) {}

    /**
     * @throws ClientNotFound
     * @throws ClientNotErasable
     */
    public function handle(Connection $db, string $tenantId, string $clientId, ActorKind $actor = ActorKind::Ops, ?string $actorId = null): ErasedClient
    {
        $client = $db->table('clients')->where('tenant_id', $tenantId)->where('id', $clientId)->first()
            ?? throw new ClientNotFound($clientId);

        if ($client->merged_into_id !== null) {
            throw new ClientNotErasable((string) $client->merged_into_id);
        }

        /** @var list<string> $ids */
        $ids = array_map(static fn (stdClass $row): string => (string) $row->id, $db->select(<<<'SQL'
            with recursive merged(id) as (
              select ?::uuid
              union
              select c.id from clients c join merged m on c.merged_into_id = m.id where c.tenant_id = ?
            )
            select id from merged order by id
            SQL, [$clientId, $tenantId]));

        $erasedName = (string) __('clients.erased_name');
        // Плани агента — першими: підтвердження плану теж блокує рядок плану раніше за записи.
        $turns = $this->ai->handle($db, $ids, $erasedName);
        $appointments = $this->appointments->handle($db, $tenantId, $ids, $erasedName);

        ClientRows::lockMany($db, $tenantId, $ids);

        $db->table('clients')->where('tenant_id', $tenantId)->whereIn('id', $ids)->update([
            'display_name' => $erasedName,
            'phone_e164' => null,
            'phone_verified_at' => null,
            'phone_source' => null,
            'notes' => null,
            'blocked_reason' => null,
            'erased_at' => $db->raw('coalesce(erased_at, now())'),
            'version' => $db->raw('version + 1'),
            'updated_at' => $db->raw('now()'),
        ]);

        $db->table('client_aliases')->where('tenant_id', $tenantId)->whereIn('client_id', $ids)->delete();

        /** @var list<string> $identities */
        $identities = $db->table('channel_identities')->where('tenant_id', $tenantId)->whereIn('client_id', $ids)
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(fn (mixed $id): string => (string) $id)->all();
        $this->conversations->handle($db, $tenantId, $identities);

        // Зовнішній id — «erased:<id>» (ChannelIdentityView::ERASED_PREFIX): відповісти такій ідентичності нікому.
        $db->update(<<<'SQL'
            update channel_identities
               set client_id = null, link_status = 'unlinked', profile = '{}'::jsonb, phone_e164 = null, phone_source = null,
                   phone_verified_at = null, external_user_id = ? || id::text, updated_at = now()
             where tenant_id = ? and id = any(?::uuid[])
            SQL, [ChannelIdentityView::ERASED_PREFIX, $tenantId, self::uuidArray($identities)]);

        $db->table('client_consents')->where('tenant_id', $tenantId)->whereIn('client_id', $ids)
            ->update(['ip_truncated' => null, 'user_agent_hash' => null]);

        $db->update(<<<'SQL'
            update client_merges
               set snapshot = (snapshot - 'into_before' - 'into_after') || '{"erased": true}'::jsonb
             where tenant_id = ? and (from_client_id = any(?::uuid[]) or into_client_id = any(?::uuid[]))
            SQL, [$tenantId, self::uuidArray($ids), self::uuidArray($ids)]);

        foreach ($ids as $id) {
            $db->selectOne('select scrub_client_pii(?::uuid)', [$id]);
        }

        // Збережені відповіді для повторів за Idempotency-Key (24 год): запис майстром повертає клієнта з ім'ям
        // і телефоном. Повтор після стирання виконається заново — для стертого клієнта це правильно.
        $db->delete(
            'delete from idempotency_keys where tenant_id = ? and response_body::text like any (?::text[])',
            [$tenantId, '{'.implode(',', array_map(static fn (string $id): string => '"%'.$id.'%"', $ids)).'}'],
        );

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'client',
            entityId: $clientId,
            operation: 'client.erase',
            after: ['erased_client_ids' => $ids, 'appointments' => $appointments, 'agent_turns' => $turns],
        );

        $this->calendarVersion->handle($db, $tenantId);
        $this->effects->changed($tenantId, $ids);

        return new ErasedClient($ids, $appointments);
    }

    /**
     * @param  list<string>  $ids
     */
    private static function uuidArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }
}
