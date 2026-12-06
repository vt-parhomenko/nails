<?php

namespace Tests\Support\Schema;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Фікстури справжньої схеми для тестів (задача 1.1.3). Пишуться через pgsql_migrator (BYPASSRLS), бо nails_app
 * не може створювати тенантів, а тести перевіряють саме обмеження БД. Перевірки йдуть під nails_app.
 */
final class Seed
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function tenant(array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('tenants')->insert(array_merge([
            'id' => $id,
            'slug' => 't-'.Str::lower(Str::random(10)),
            'name' => 'Студія '.Str::random(4),
        ], $attributes));

        return $id;
    }

    public static function user(?string $phone = null): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('users')->insert([
            'id' => $id,
            'phone_e164' => $phone ?? '+38067'.random_int(1_000_000, 9_999_999),
        ]);

        return $id;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function staff(string $tenantId, ?string $userId = null, array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('staff')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'display_name' => 'Олена',
        ], $attributes));

        return $id;
    }

    public static function membership(string $tenantId, string $userId, string $staffId, string $status = 'active', string $role = 'owner'): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('tenant_memberships')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'staff_id' => $staffId,
            'role' => $role,
            'status' => $status,
        ]);

        return $id;
    }

    /**
     * Позиція запису (appointment_items).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function appointmentItem(string $tenantId, string $appointmentId, string $serviceId, array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('appointment_items')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenantId,
            'appointment_id' => $appointmentId,
            'service_id' => $serviceId,
            'kind' => 'main',
            'name_snapshot' => 'Манікюр',
            'duration_min' => 60,
            'price_amount' => 50000,
        ], $attributes));

        return $id;
    }

    public static function client(string $tenantId, ?string $phone = null): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('clients')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'display_name' => 'Ірина',
            'phone_e164' => $phone,
        ]);

        return $id;
    }

    /**
     * @return array{category: string, service: string}
     */
    public static function catalog(): array
    {
        $category = (string) Str::uuid7();
        $service = (string) Str::uuid7();
        $suffix = Str::lower(Str::random(6));

        self::db()->table('catalog_categories')->insert(['id' => $category, 'code' => "manicure_{$suffix}", 'name_uk' => 'Манікюр']);
        self::db()->table('catalog_services')->insert([
            'id' => $service,
            'category_id' => $category,
            'code' => "manicure_classic_{$suffix}",
            'name_uk' => 'Манікюр класичний',
            'default_kind' => 'main',
        ]);

        return ['category' => $category, 'service' => $service];
    }

    /**
     * Дефолтний рядок booking_rules (усі поля заповнені, як вимагає CHECK).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function bookingRules(string $tenantId, array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('booking_rules')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenantId,
            'min_lead_minutes' => 0,
            'horizon_days' => 60,
            'slot_step_minutes' => null,
            'default_buffer_before_min' => 0,
            'default_buffer_after_min' => 0,
            'compaction_enabled' => false,
            'compaction_slots' => 3,
            'confirmation_mode' => 'auto',
            'reminders_enabled' => true,
            'reminder_time' => '18:00',
            'allow_any_staff' => false,
        ], $attributes));

        return $id;
    }

    /**
     * Версія тижневого шаблону з інтервалами: [weekday, 'HH:MM', 'HH:MM', 'work'|'break'].
     *
     * @param  list<array{int, string, string, string}>  $intervals
     */
    public static function weeklyTemplate(string $tenantId, string $staffId, string $validFrom, ?string $validTo, array $intervals): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('schedule_templates')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'valid_from' => $validFrom,
            'valid_to' => $validTo,
        ]);

        foreach ($intervals as [$weekday, $start, $end, $kind]) {
            self::db()->table('schedule_template_intervals')->insert([
                'tenant_id' => $tenantId,
                'template_id' => $id,
                'weekday' => $weekday,
                'start_time' => $start,
                'end_time' => $end,
                'kind' => $kind,
            ]);
        }

        return $id;
    }

    /**
     * Основна послуга тенанта.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function service(string $tenantId, int $durationMin = 60, array $attributes = []): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('services')->insert(array_merge([
            'id' => $id,
            'tenant_id' => $tenantId,
            'kind' => 'main',
            'name' => 'Манікюр',
            'duration_min' => $durationMin,
            'price_amount' => 50000,
        ], $attributes));

        return $id;
    }

    /**
     * Додаткова послуга (kind = addon), дозволена до основних послуг чи комбо $toServices (service_addons).
     *
     * @param  list<string>  $toServices
     * @param  array<string, mixed>  $attributes
     */
    public static function addon(string $tenantId, array $toServices, int $durationMin = 30, array $attributes = []): string
    {
        $id = self::service($tenantId, $durationMin, array_merge(['kind' => 'addon', 'name' => 'Дизайн'], $attributes));

        foreach ($toServices as $serviceId) {
            self::db()->table('service_addons')->insert([
                'tenant_id' => $tenantId,
                'service_id' => $serviceId,
                'addon_service_id' => $id,
                'position' => self::db()->table('service_addons')->where('service_id', $serviceId)->count(),
            ]);
        }

        return $id;
    }

    /**
     * Комбо (kind = combo) з власними тривалістю й ціною і складовими $items (service_combo_items).
     *
     * @param  list<string>  $items
     * @param  array<string, mixed>  $attributes
     */
    public static function combo(string $tenantId, array $items, int $durationMin = 120, array $attributes = []): string
    {
        $id = self::service($tenantId, $durationMin, array_merge(['kind' => 'combo', 'name' => 'Манікюр + педикюр', 'price_amount' => 90000], $attributes));

        foreach ($items as $position => $itemId) {
            self::db()->table('service_combo_items')->insert([
                'tenant_id' => $tenantId,
                'combo_service_id' => $id,
                'item_service_id' => $itemId,
                'position' => $position,
            ]);
        }

        return $id;
    }

    /**
     * Перевизначення послуги для майстра (staff_services): null — як у послузі; is_enabled = false — не виконує.
     */
    public static function staffService(string $tenantId, string $staffId, string $serviceId, ?int $durationMin = null, ?int $priceAmount = null, bool $isEnabled = true): void
    {
        self::db()->table('staff_services')->insert([
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'service_id' => $serviceId,
            'duration_min' => $durationMin,
            'price_amount' => $priceAmount,
            'is_enabled' => $isEnabled,
        ]);
    }

    /**
     * Рядок appointments для вставки (тригер сам заповнить occupied).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function appointment(string $tenantId, string $staffId, string $clientId, string $startsAt, string $endsAt, array $attributes = []): array
    {
        return array_merge([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenantId,
            'staff_id' => $staffId,
            'client_id' => $clientId,
            'status' => 'confirmed',
            'source' => 'web',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'total_duration_min' => 60,
            'client_name_snapshot' => 'Ірина',
            'created_by_type' => 'client_web',
        ], $attributes);
    }

    /**
     * SQLSTATE помилки, яку кидає $fn, або null, якщо помилки немає.
     */
    public static function sqlState(callable $fn): ?string
    {
        try {
            $fn();

            return null;
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    }

    /**
     * Значення з CHECK-обмеження виду «column IN (...)» (Laravel enum()).
     *
     * @return list<string>
     */
    public static function checkValues(string $table, string $constraint): array
    {
        $row = self::db()->selectOne(
            'select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = ?::regclass and conname = ?',
            [$table, $constraint],
        );

        preg_match_all("/'([^']+)'::/", (string) ($row->def ?? ''), $matches);
        $values = $matches[1];
        sort($values);

        return $values;
    }

    public static function db(): Connection
    {
        return DB::connection('pgsql_migrator');
    }
}
