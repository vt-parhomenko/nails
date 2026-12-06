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

    public static function staff(string $tenantId, ?string $userId = null): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('staff')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'display_name' => 'Олена',
        ]);

        return $id;
    }

    public static function membership(string $tenantId, string $userId, string $staffId, string $status = 'active'): string
    {
        $id = (string) Str::uuid7();

        self::db()->table('tenant_memberships')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'staff_id' => $staffId,
            'role' => 'owner',
            'status' => $status,
        ]);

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
