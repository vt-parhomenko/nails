<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\ClientRef;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Клієнт за телефоном з веб-форми запису (арх. 4.5, правила склейки; 6.5, крок 3).
 *
 * Номер з форми не підтверджено (без SMS-коду), тож:
 * - запис прив'язується до живого (не склеєного й не стертого) клієнта з цим номером, щоб майстер бачив історію;
 * - ім'я з форми клієнта не перезаписує — воно йде в appointments.client_name_snapshot;
 * - нового клієнта створюємо з іменем з форми, phone_source = web_form, first_channel = web.
 *
 * Паралельні записи з тим самим новим номером не створюють двох клієнтів: INSERT … ON CONFLICT DO NOTHING на
 * частковому унікальному індексі clients_phone_unique чекає на конкурентну транзакцію, а після її коміту SELECT
 * бачить її рядок. Працює на з'єднанні й у транзакції тенанта викликача (RLS).
 */
final class FindOrCreateClientByPhone
{
    public const string PHONE_SOURCE_WEB_FORM = 'web_form';

    public const string FIRST_CHANNEL_WEB = 'web';

    /**
     * @param  string  $phoneSource  звідки номер для нового клієнта (web_form; майстер — FindOrCreateClientForStaff)
     * @param  string|null  $createdByStaffId  хто з майстрів створив клієнта (запис майстром)
     */
    public function handle(
        Connection $db,
        string $tenantId,
        string $phoneE164,
        string $name,
        string $phoneSource = self::PHONE_SOURCE_WEB_FORM,
        string $firstChannel = self::FIRST_CHANNEL_WEB,
        ?string $createdByStaffId = null,
    ): ClientRef {
        $inserted = $db->selectOne(<<<'SQL'
            insert into clients (id, tenant_id, display_name, phone_e164, phone_source, first_channel, created_by_staff_id, created_at, updated_at)
            values (?, ?, ?, ?, ?, ?, ?, now(), now())
            on conflict (tenant_id, phone_e164) where phone_e164 is not null and merged_into_id is null and erased_at is null
            do nothing
            returning id
            SQL, [(string) Str::uuid7(), $tenantId, $name, $phoneE164, $phoneSource, $firstChannel, $createdByStaffId]);

        $insertedId = is_object($inserted) ? ($inserted->id ?? null) : null;

        if (is_string($insertedId)) {
            return new ClientRef($insertedId, isBlocked: false, created: true);
        }

        $existing = $db->table('clients')
            ->where('tenant_id', $tenantId)
            ->where('phone_e164', $phoneE164)
            ->whereNull('merged_into_id')
            ->whereNull('erased_at')
            ->first(['id', 'blocked_at']);

        if ($existing === null) {
            throw new LogicException('A client with this phone conflicted on insert but is not visible.');
        }

        return new ClientRef((string) $existing->id, isBlocked: $existing->blocked_at !== null, created: false);
    }
}
