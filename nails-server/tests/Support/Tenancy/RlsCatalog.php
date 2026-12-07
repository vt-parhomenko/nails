<?php

namespace Tests\Support\Tenancy;

use Illuminate\Database\Connection;

/**
 * Перевірка каталогу БД (арх. 5.7, п. 1). Повертає список порушень; порожній — усе гаразд.
 *
 * - Кожна таблиця схеми public або є в allowlist глобальних, або має tenant_id uuid NOT NULL,
 *   relrowsecurity, relforcerowsecurity і політику tenant_isolation (FOR ALL TO nails_app,
 *   USING і WITH CHECK через app_tenant_id()); інших дозвільних (permissive) політик немає.
 * - Глобальна таблиця не має RLS і tenant_id; tenant_id дозволено лише окремому переліку
 *   GLOBAL_TABLES_WITH_TENANT_ID (членства й токени, арх. 4.1).
 * - Власник кожної таблиці — nails_migrator (інакше не діють права за замовчуванням з 01-roles.sql).
 * - Кожен FK на тенантну таблицю складений із tenant_id.
 * - Кожна SECURITY DEFINER-функція має search_path у proconfig, належить nails_migrator
 *   і виконується лише nails_app (не PUBLIC).
 */
final class RlsCatalog
{
    /**
     * Глобальні таблиці без RLS (арх. 4.1). Кожна нова потрапляє сюди свідомо, з рев'ю.
     */
    public const array GLOBAL_TABLES = [
        'migrations',
        'failed_jobs',
        // Ідентичність і доступ: потрібні до визначення тенанта (арх. 4.1, 5.5).
        'users',
        'tenant_memberships',
        'personal_access_tokens',
        // Спільні довідники й шаблони: nails_app лише читає (catalog_*) або лише додає (consent_documents).
        'catalog_categories',
        'catalog_services',
        'consent_documents',
        // Розмовні форми імен для пошуку клієнтів: nails_app лише читає, наповнює names:seed під nails_ops (1.2.6).
        'name_variants',
        // Журнал консолі оператора: пише лише nails_ops, nails_app доступу не має (арх. 4.1, 14.7).
        'ops_audit_log',
        // Облік витрат (1.5.1, арх. 4.1): каталог моделей OpenRouter і курс НБУ (пише планувальник, без DELETE), тарифи
        // провайдерів і витрати, що не належать тенанту (лише додаються).
        'ai_models',
        'fx_rates',
        'provider_prices',
        'system_costs',
        // Шлюз OpenRouter (1.5.2, арх. 4.1): знімки накопиченої витрати ключів prod, nonprod і bench (лише додаються).
        'ai_key_usage_snapshots',
        // Лише в тестових БД: зразок глобального довідника (tests/database/migrations).
        'rls_probe_dictionary',
    ];

    /**
     * Глобальні таблиці, яким tenant_id дозволено: членства й токени шукаються до визначення тенанта
     * (вхід, auth:sanctum), тож RLS на них немає, а запити завжди фільтрують за user_id або id токена.
     * FK з них на тенантні таблиці однаково мають бути складеними.
     */
    public const array GLOBAL_TABLES_WITH_TENANT_ID = [
        'tenant_memberships',
        'personal_access_tokens',
    ];

    /** Тенантні таблиці, ключ яких — сам id (арх. 5.2). */
    public const array TENANT_ROOTS = ['tenants'];

    /**
     * @return list<string>
     */
    public static function violations(Connection $db): array
    {
        $tables = $db->select(<<<'SQL'
            select c.relname as name,
                   c.relrowsecurity as rls,
                   c.relforcerowsecurity as force_rls,
                   pg_get_userbyid(c.relowner) as owner,
                   exists (
                       select from pg_attribute a
                        where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped
                   ) as has_tenant_id,
                   exists (
                       select from pg_attribute a
                        where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped
                          and a.attnotnull and a.atttypid = 'uuid'::regtype
                   ) as tenant_id_ok
              from pg_class c
             where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p')
             order by c.relname
            SQL);

        $violations = [];

        foreach ($tables as $table) {
            if ($table->owner !== 'nails_migrator') {
                $violations[] = "{$table->name}: owner is {$table->owner}, expected nails_migrator";
            }

            if (in_array($table->name, self::GLOBAL_TABLES, true)) {
                if ($table->has_tenant_id && ! in_array($table->name, self::GLOBAL_TABLES_WITH_TENANT_ID, true)) {
                    $violations[] = "{$table->name}: global table must not have tenant_id";
                }

                if ($table->rls) {
                    $violations[] = "{$table->name}: global table must not have row level security";
                }

                continue;
            }

            $isRoot = in_array($table->name, self::TENANT_ROOTS, true);
            $key = $isRoot ? 'id' : 'tenant_id';

            if (! $isRoot && ! $table->tenant_id_ok) {
                $violations[] = "{$table->name}: neither in the global allowlist nor has tenant_id uuid not null";

                continue;
            }

            if (! $table->rls) {
                $violations[] = "{$table->name}: row level security is not enabled";
            }

            if (! $table->force_rls) {
                $violations[] = "{$table->name}: row level security is not forced";
            }

            array_push($violations, ...self::policyViolations($db, $table->name, $key));
        }

        // FK на глобальну таблицю (наприклад, services → catalog_services) правилу складених ключів не підлягає.
        array_push($violations, ...self::foreignKeyViolations($db, self::GLOBAL_TABLES));
        array_push($violations, ...self::securityDefinerViolations($db));

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function policyViolations(Connection $db, string $table, string $key): array
    {
        $policies = $db->select(<<<'SQL'
            select p.polname as name,
                   p.polcmd as cmd,
                   p.polpermissive as permissive,
                   coalesce((select json_agg(case when r = 0 then 'PUBLIC' else pg_get_userbyid(r) end order by 1)
                               from unnest(p.polroles) r), '[]') as roles,
                   pg_get_expr(p.polqual, p.polrelid) as qual,
                   pg_get_expr(p.polwithcheck, p.polrelid) as with_check
              from pg_policy p
             where p.polrelid = ('public.' || quote_ident(?))::regclass
            SQL, [$table]);

        $violations = [];
        $expected = "({$key} = ( SELECT app_tenant_id() AS app_tenant_id))";
        $found = false;

        foreach ($policies as $policy) {
            if ($policy->name !== 'tenant_isolation') {
                if ($policy->permissive) {
                    $violations[] = "{$table}: extra permissive policy {$policy->name} widens tenant isolation";
                }

                continue;
            }

            $found = true;

            if ($policy->cmd !== '*' || ! $policy->permissive || json_decode($policy->roles) !== ['nails_app']) {
                $violations[] = "{$table}: policy tenant_isolation must be permissive FOR ALL TO nails_app";
            }

            if ($policy->qual !== $expected || $policy->with_check !== $expected) {
                $violations[] = "{$table}: policy tenant_isolation must use and check {$expected}";
            }
        }

        if (! $found) {
            $violations[] = "{$table}: policy tenant_isolation is missing";
        }

        return $violations;
    }

    /**
     * @param  array<int, string>  $globals
     * @return list<string>
     */
    private static function foreignKeyViolations(Connection $db, array $globals): array
    {
        $keys = $db->select(<<<'SQL'
            select con.conname as name,
                   src.relname as source,
                   dst.relname as target,
                   array_to_json(array(
                       select a.attname from unnest(con.conkey) with ordinality k(attnum, n)
                         join pg_attribute a on a.attrelid = con.conrelid and a.attnum = k.attnum
                        order by k.n)) as source_columns,
                   array_to_json(array(
                       select a.attname from unnest(con.confkey) with ordinality k(attnum, n)
                         join pg_attribute a on a.attrelid = con.confrelid and a.attnum = k.attnum
                        order by k.n)) as target_columns
              from pg_constraint con
              join pg_class src on src.oid = con.conrelid
              join pg_class dst on dst.oid = con.confrelid
             where con.contype = 'f' and src.relnamespace = 'public'::regnamespace
             order by con.conname
            SQL);

        $violations = [];

        foreach ($keys as $fk) {
            if (in_array($fk->target, $globals, true)) {
                continue;
            }

            $targetKey = in_array($fk->target, self::TENANT_ROOTS, true) ? 'id' : 'tenant_id';
            /** @var list<string> $sourceColumns */
            $sourceColumns = json_decode($fk->source_columns, true);
            /** @var list<string> $targetColumns */
            $targetColumns = json_decode($fk->target_columns, true);
            $position = array_search($targetKey, $targetColumns, true);

            if ($position === false || ($sourceColumns[$position] ?? null) !== 'tenant_id') {
                $violations[] = "{$fk->source}: foreign key {$fk->name} to tenant table {$fk->target} must include tenant_id";
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function securityDefinerViolations(Connection $db): array
    {
        $functions = $db->select(<<<'SQL'
            select p.oid::regprocedure::text as signature,
                   pg_get_userbyid(p.proowner) as owner,
                   coalesce(array_to_json(p.proconfig), '[]') as config,
                   p.proacl is null as default_acl,
                   coalesce((select json_agg(case when x.grantee = 0 then 'PUBLIC' else pg_get_userbyid(x.grantee) end)
                               from aclexplode(p.proacl) x
                              where x.privilege_type = 'EXECUTE'), '[]') as executors
              from pg_proc p
             where p.pronamespace = 'public'::regnamespace and p.prosecdef
             order by 1
            SQL);

        $violations = [];

        foreach ($functions as $function) {
            /** @var list<string> $config */
            $config = json_decode($function->config, true);
            /** @var list<string> $executors */
            $executors = json_decode($function->executors, true);

            if (array_filter($config, fn (string $item): bool => str_starts_with($item, 'search_path=')) === []) {
                $violations[] = "{$function->signature}: SECURITY DEFINER function must set search_path";
            }

            if ($function->owner !== 'nails_migrator') {
                $violations[] = "{$function->signature}: SECURITY DEFINER function must be owned by nails_migrator";
            }

            if ($function->default_acl || in_array('PUBLIC', $executors, true)) {
                $violations[] = "{$function->signature}: SECURITY DEFINER function must not be executable by PUBLIC";
            }

            if (array_diff($executors, ['nails_migrator', 'nails_app']) !== []) {
                $violations[] = "{$function->signature}: SECURITY DEFINER function may be executed only by nails_app";
            }
        }

        return $violations;
    }
}
