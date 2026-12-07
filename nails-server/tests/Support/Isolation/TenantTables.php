<?php

namespace Tests\Support\Isolation;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy\RlsCatalog;

/**
 * Тенантні таблиці справжньої схеми для тестів ізоляції (арх. 5.7, задача 1.2.8). Перелік береться з каталогу БД
 * (таблиці з RLS), а не з коду: нова таблиця сама потрапляє в усі перевірки, а TenantFixture має її заповнити.
 * Читання — через pgsql_migrator (BYPASSRLS): так видно, що рядки справді є і що їх ніхто не змінив.
 */
final class TenantTables
{
    /**
     * Тенантні таблиці схеми (з RLS) за абеткою, без тестових rls_probe_* (tests/database/migrations).
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return array_values(array_map(
            fn (object $row): string => (string) $row->relname,
            self::db()->select(<<<'SQL'
                select relname from pg_class
                 where relnamespace = 'public'::regnamespace and relkind in ('r', 'p') and relrowsecurity
                   and relname not like 'rls\_probe\_%'
                 order by relname
                SQL),
        ));
    }

    /** Колонка тенанта: у tenants — сам id (арх. 5.2), в інших — tenant_id. */
    public static function key(string $table): string
    {
        return in_array($table, RlsCatalog::TENANT_ROOTS, true) ? 'id' : 'tenant_id';
    }

    /**
     * Колонки, які можна вставити явно (без згенерованих, як clients.search_name), у порядку таблиці.
     *
     * @return list<string>
     */
    public static function insertableColumns(string $table): array
    {
        return array_values(array_map(
            fn (object $row): string => (string) $row->attname,
            self::db()->select(<<<'SQL'
                select attname from pg_attribute
                 where attrelid = ('public.' || quote_ident(?))::regclass and attnum > 0 and not attisdropped
                   and attgenerated = '' and attidentity <> 'a'
                 order by attnum
                SQL, [$table]),
        ));
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::db()->selectOne(<<<'SQL'
            select exists (
                select from pg_attribute
                 where attrelid = ('public.' || quote_ident(?))::regclass and attname = ? and not attisdropped
            ) as present
            SQL, [$table, $column])->present === true;
    }

    public static function count(string $table, string $tenantId): int
    {
        return self::db()->table($table)->where(self::key($table), $tenantId)->count();
    }

    /** Будь-який рядок тенанта як JSON (для спроб вставити його копію). */
    public static function sampleRow(string $table, string $tenantId): ?string
    {
        $row = self::db()->selectOne(
            'select to_jsonb(t)::text as row from public.'.self::quote($table).' t where '.self::quote(self::key($table)).' = ? limit 1',
            [$tenantId],
        );

        return $row === null ? null : (string) $row->row;
    }

    /**
     * Усі рядки тенанта в тенантних таблицях, а також його членства й токени (глобальні таблиці з tenant_id) —
     * для порівняння «до» й «після».
     *
     * @return array<string, list<string>>
     */
    public static function snapshot(string $tenantId): array
    {
        $snapshot = [];

        foreach ([...self::all(), ...RlsCatalog::GLOBAL_TABLES_WITH_TENANT_ID] as $table) {
            $snapshot[$table] = array_values(array_map(
                fn (object $row): string => (string) $row->row,
                self::db()->select(
                    'select to_jsonb(t)::text as row from public.'.self::quote($table).' t where '.self::quote(self::key($table)).' = ? order by 1',
                    [$tenantId],
                ),
            ));
        }

        return $snapshot;
    }

    /**
     * Позначки тенанта, яких не має бути в жодній відповіді іншому тенанту: id тенанта, slug і назва, id рядків
     * усіх тенантних таблиць, public_id записів, id членств, токенів і користувачів, телефони клієнтів і
     * користувачів, зовнішні id ідентичностей каналів.
     *
     * @return list<string>
     */
    public static function markers(string $tenantId): array
    {
        $db = self::db();
        $tenant = $db->table('tenants')->where('id', $tenantId)->first(['slug', 'name']);
        $markers = [$tenantId, (string) ($tenant->slug ?? ''), (string) ($tenant->name ?? '')];

        foreach (self::all() as $table) {
            if (self::hasColumn($table, 'id')) {
                array_push($markers, ...$db->table($table)->where(self::key($table), $tenantId)->pluck('id')->map(fn ($id): string => (string) $id)->all());
            }
        }

        $userIds = $db->table('tenant_memberships')->where('tenant_id', $tenantId)->pluck('user_id')->all();

        array_push(
            $markers,
            ...$db->table('appointments')->where('tenant_id', $tenantId)->pluck('public_id')->all(),
            ...$db->table('clients')->where('tenant_id', $tenantId)->whereNotNull('phone_e164')->pluck('phone_e164')->all(),
            ...$db->table('channel_identities')->where('tenant_id', $tenantId)->pluck('external_user_id')->all(),
            ...$db->table('tenant_memberships')->where('tenant_id', $tenantId)->pluck('id')->all(),
            ...$db->table('personal_access_tokens')->where('tenant_id', $tenantId)->pluck('id')->all(),
            ...$userIds,
            ...$db->table('users')->whereIn('id', $userIds)->pluck('phone_e164')->all(),
        );

        return array_values(array_unique(array_filter(array_map('strval', $markers), fn (string $marker): bool => $marker !== '')));
    }

    public static function quote(string $identifier): string
    {
        return '"'.str_replace('"', '""', $identifier).'"';
    }

    private static function db(): Connection
    {
        return DB::connection('pgsql_migrator');
    }
}
