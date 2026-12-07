<?php

namespace App\Modules\Clients\Actions;

use App\Modules\Clients\Data\ClientRef;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Клієнт для запису майстром (POST /api/v1/appointments, задача 1.2.5; правила склейки — арх. 4.5).
 *
 * - З телефоном: прив'язка до живого клієнта з цим номером (ім'я, яке записав майстер раніше, не перезаписується),
 *   інакше новий клієнт. Паралельні записи з тим самим новим номером не створюють двох клієнтів — так само, як
 *   публічний запис (FindOrCreateClientByPhone: INSERT … ON CONFLICT DO NOTHING на clients_phone_unique).
 * - Без телефону: завжди новий клієнт лише з іменем — майстер не завжди знає номер («запиши Лену»). Пошук і склейка
 *   таких клієнтів — задача 1.2.6.
 *
 * phone_source = staff, first_channel = staff_app, created_by_staff_id — хто записав (арх. 5.6: майстер бачить
 * клієнтів, яких створив). Працює на з'єднанні й у транзакції тенанта викликача (RLS).
 */
final readonly class FindOrCreateClientForStaff
{
    public const string PHONE_SOURCE_STAFF = 'staff';

    public const string FIRST_CHANNEL_STAFF_APP = 'staff_app';

    public function __construct(private FindOrCreateClientByPhone $byPhone) {}

    public function handle(Connection $db, string $tenantId, string $name, ?string $phoneE164, string $createdByStaffId): ClientRef
    {
        if ($phoneE164 !== null) {
            return $this->byPhone->handle($db, $tenantId, $phoneE164, $name, self::PHONE_SOURCE_STAFF, self::FIRST_CHANNEL_STAFF_APP, $createdByStaffId);
        }

        $id = (string) Str::uuid7();

        $db->table('clients')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'display_name' => $name,
            'phone_source' => null,
            'first_channel' => self::FIRST_CHANNEL_STAFF_APP,
            'created_by_staff_id' => $createdByStaffId,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        return new ClientRef($id, isBlocked: false, created: true);
    }
}
