<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Schema\Seed;
use Tests\Support\Tenancy\Probe;

/*
 * Арх. 5.1 і 5.7, п. 6: ролі й привілеї. Рантайм (з'єднання pgsql) працює під nails_app,
 * яка не може змінити схему, обійти RLS чи стати іншою роллю.
 */

/**
 * Виконує SQL під nails_app і повертає SQLSTATE помилки (або null, якщо помилки немає).
 */
function sqlStateAsApp(string $sql): ?string
{
    try {
        DB::connection('pgsql')->statement($sql);

        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }
}

it('runs the application connections as nails_app and migrations as nails_migrator', function () {
    expect(DB::connection('pgsql')->selectOne('select current_user as u')->u)->toBe('nails_app')
        ->and(DB::connection('pgsql_audit')->selectOne('select current_user as u')->u)->toBe('nails_app')
        ->and(Probe::migrator()->selectOne('select current_user as u')->u)->toBe('nails_migrator');
});

it('creates the roles with the attributes from the architecture', function () {
    $roles = collect(Probe::migrator()->select(<<<'SQL'
        select rolname, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls, rolinherit, rolcanlogin
          from pg_roles where rolname like 'nails\_%' order by rolname
        SQL))->keyBy('rolname')->map(fn (object $r): array => [
        'super' => $r->rolsuper, 'createdb' => $r->rolcreatedb, 'createrole' => $r->rolcreaterole,
        'bypassrls' => $r->rolbypassrls, 'inherit' => $r->rolinherit, 'login' => $r->rolcanlogin,
    ])->all();

    expect($roles)->toBe([
        'nails_app' => ['super' => false, 'createdb' => false, 'createrole' => false, 'bypassrls' => false, 'inherit' => false, 'login' => true],
        'nails_migrator' => ['super' => false, 'createdb' => false, 'createrole' => false, 'bypassrls' => true, 'inherit' => true, 'login' => true],
        'nails_ops' => ['super' => false, 'createdb' => false, 'createrole' => false, 'bypassrls' => true, 'inherit' => false, 'login' => true],
    ]);
});

it('applies the session limits of the runtime roles', function () {
    $app = DB::connection('pgsql');

    expect($app->selectOne('show statement_timeout')->statement_timeout)->toBe('15s')
        ->and($app->selectOne('show idle_in_transaction_session_timeout')->idle_in_transaction_session_timeout)->toBe('30s')
        ->and(Probe::migrator()->selectOne('show lock_timeout')->lock_timeout)->toBe('5s');
});

it('forbids nails_app to change the schema or to become another role', function (string $sql) {
    expect(sqlStateAsApp($sql))->toBe('42501');
})->with([
    'TRUNCATE' => 'truncate rls_probe_notes',
    'ALTER TABLE' => 'alter table rls_probe_notes add column hacked text',
    'DISABLE RLS' => 'alter table rls_probe_notes disable row level security',
    'DROP TABLE' => 'drop table rls_probe_notes',
    'CREATE TABLE' => 'create table public.hacked (id int)',
    'CREATE SCHEMA' => 'create schema hacked',
    'CREATE FUNCTION' => 'create function public.hacked() returns int language sql as $$ select 1 $$',
    'SET ROLE nails_migrator' => 'set role nails_migrator',
    'SET ROLE nails_ops' => 'set role nails_ops',
    'SET SESSION AUTHORIZATION' => 'set session authorization nails_migrator',
]);

it('forbids UPDATE and DELETE in append-only tables', function () {
    $tenant = Probe::tenant();
    Probe::migrator()->table('rls_probe_events')->insert(['tenant_id' => $tenant, 'payload' => 'created']);

    expect(sqlStateAsApp("update rls_probe_events set payload = 'changed'"))->toBe('42501')
        ->and(sqlStateAsApp('delete from rls_probe_events'))->toBe('42501')
        ->and(Probe::countAll('rls_probe_events', $tenant))->toBe(1);
});

it('lets nails_app only read global dictionaries', function () {
    Probe::migrator()->table('rls_probe_dictionary')->insert(['code' => 'manicure']);

    expect(DB::connection('pgsql')->table('rls_probe_dictionary')->count())->toBe(1)
        ->and(sqlStateAsApp("insert into rls_probe_dictionary (code) values ('pedicure')"))->toBe('42501')
        ->and(sqlStateAsApp("update rls_probe_dictionary set code = 'x'"))->toBe('42501')
        ->and(sqlStateAsApp('delete from rls_probe_dictionary'))->toBe('42501');
});

it('grants functions to nobody by default, app_tenant_id only to the runtime roles', function () {
    $db = Probe::migrator();
    $db->beginTransaction();

    try {
        $db->statement('create function rls_default_acl_probe() returns int language sql as $$ select 1 $$');

        $probe = $db->selectOne(<<<'SQL'
            select has_function_privilege('nails_app', 'rls_default_acl_probe()', 'EXECUTE') as app,
                   has_function_privilege('nails_ops', 'rls_default_acl_probe()', 'EXECUTE') as ops
            SQL);
    } finally {
        $db->rollBack();
    }

    $tenantFn = $db->selectOne(<<<'SQL'
        select has_function_privilege('nails_app', 'app_tenant_id()', 'EXECUTE') as app,
               has_function_privilege('nails_ops', 'app_tenant_id()', 'EXECUTE') as ops,
               exists (select from pg_proc p, aclexplode(p.proacl) x
                        where p.proname = 'app_tenant_id' and x.grantee = 0) as public
        SQL);

    expect([$probe->app, $probe->ops])->toBe([false, false])
        ->and([$tenantFn->app, $tenantFn->ops, $tenantFn->public])->toBe([true, true, false]);
});

/*
 * Те саме на справжніх таблицях схеми (задача 1.1.3).
 */

it('lets nails_app only read the global service catalog', function () {
    $catalog = Seed::catalog();

    expect(DB::connection('pgsql')->table('catalog_services')->where('id', $catalog['service'])->count())->toBe(1)
        ->and(DB::connection('pgsql')->table('catalog_categories')->where('id', $catalog['category'])->count())->toBe(1)
        ->and(sqlStateAsApp("insert into catalog_categories (code, name_uk) values ('hacked', 'x')"))->toBe('42501')
        ->and(sqlStateAsApp("insert into catalog_services (category_id, code, name_uk, default_kind) values ('{$catalog['category']}', 'hacked', 'x', 'main')"))->toBe('42501')
        ->and(sqlStateAsApp("update catalog_services set name_uk = 'x'"))->toBe('42501')
        ->and(sqlStateAsApp("update catalog_categories set name_uk = 'x'"))->toBe('42501')
        ->and(sqlStateAsApp('delete from catalog_services'))->toBe('42501')
        ->and(sqlStateAsApp('delete from catalog_categories'))->toBe('42501');
});

it('lets nails_app only read the global name variants', function () {
    Probe::migrator()->table('name_variants')->insert(['canonical' => 'олена', 'variant' => 'лена']);

    expect(DB::connection('pgsql')->table('name_variants')->where('variant', 'лена')->value('canonical'))->toBe('олена')
        ->and(sqlStateAsApp("insert into name_variants (canonical, variant) values ('олена', 'хак')"))->toBe('42501')
        ->and(sqlStateAsApp("update name_variants set variant = 'хак'"))->toBe('42501')
        ->and(sqlStateAsApp('delete from name_variants'))->toBe('42501');
});

it('lets nails_ops seed the catalog but never delete from it', function () {
    $privileges = Probe::migrator()->selectOne(<<<'SQL'
        select has_table_privilege('nails_ops', 'catalog_services', 'INSERT') as ins,
               has_table_privilege('nails_ops', 'catalog_services', 'UPDATE') as upd,
               has_table_privilege('nails_ops', 'catalog_services', 'DELETE') as del,
               has_table_privilege('nails_ops', 'catalog_categories', 'DELETE') as del_categories
        SQL);

    expect([$privileges->ins, $privileges->upd, $privileges->del, $privileges->del_categories])->toBe([true, true, false, false]);
});

it('forbids nails_app to create or delete tenants', function () {
    $tenant = Seed::tenant();

    expect(sqlStateAsApp("insert into tenants (slug, name) values ('hacked', 'x')"))->toBe('42501')
        ->and(sqlStateAsApp("delete from tenants where id = '{$tenant}'"))->toBe('42501')
        ->and(Probe::migrator()->table('tenants')->where('id', $tenant)->count())->toBe(1);
});

it('keeps appointment_events, action_log and published consent texts append-only', function (string $table) {
    expect(sqlStateAsApp("update {$table} set id = id"))->toBe('42501')
        ->and(sqlStateAsApp("delete from {$table}"))->toBe('42501');
})->with(['appointment_events', 'action_log', 'consent_documents']);

it('keeps the credit ledger and the allowance history append-only and lets nails_app only add to the cost tables', function () {
    // Облік витрат (1.5.1, арх. 4.1, 4.9, 5.1): незмінний журнал кредитів, історія лімітів, витрати поза тенантами й
    // тарифи лише додаються; каталог моделей, курс, баланс, денні витрати й факти не видаляються.
    foreach (['credit_ledger', 'credit_allowances', 'system_costs', 'provider_prices'] as $table) {
        expect(sqlStateAsApp("update {$table} set id = id"))->toBe('42501')
            ->and(sqlStateAsApp("delete from {$table}"))->toBe('42501');
    }

    foreach (['ai_models', 'fx_rates', 'usage_events', 'credit_balances', 'credit_daily_usage'] as $table) {
        expect(sqlStateAsApp("delete from {$table}"))->toBe('42501');
    }

    // Шлюз OpenRouter (1.5.2): знімки витрат ключів і сирі запити LLM лише додаються (прострочені ai_payloads видаляє
    // prune_ai_payloads()), налаштування AI тенанта не видаляються.
    foreach (['ai_key_usage_snapshots' => 'usage_micros', 'ai_payloads' => 'request'] as $table => $column) {
        expect(sqlStateAsApp("update {$table} set {$column} = {$column}"))->toBe('42501')
            ->and(sqlStateAsApp("delete from {$table}"))->toBe('42501');
    }

    expect(sqlStateAsApp('delete from ai_settings'))->toBe('42501');

    // Голосові входи (1.5.3): рядки живуть разом із ходами, аудіо видаляє ai:prune-voice-audio (оновленням рядка).
    expect(sqlStateAsApp('delete from voice_inputs'))->toBe('42501');

    // Ходи агента майстра (1.5.5): сесії й ходи не видаляються застосунком (строк — окремий retention), кроки й ref сесії
    // пишуться один раз.
    foreach (['agent_sessions', 'agent_turns', 'agent_steps', 'agent_refs'] as $table) {
        expect(sqlStateAsApp("delete from {$table}"))->toBe('42501');
    }

    foreach (['agent_steps' => 'seq', 'agent_refs' => 'ref'] as $table => $column) {
        expect(sqlStateAsApp("update {$table} set {$column} = {$column}"))->toBe('42501');
    }

    // Плани дій (1.5.6): плани й пункти не видаляються застосунком (строк — окремий retention), відгуки append-only, а
    // журнал змін і далі append-only — поля плану й відкату заповнюються лише під час вставки.
    foreach (['action_plans', 'action_items', 'ai_feedback', 'action_log'] as $table) {
        expect(sqlStateAsApp("delete from {$table}"))->toBe('42501');
    }

    foreach (['ai_feedback' => 'kind', 'action_log' => 'inverse'] as $table => $column) {
        expect(sqlStateAsApp("update {$table} set {$column} = {$column}"))->toBe('42501');
    }

    $privileges = Probe::migrator()->selectOne(<<<'SQL'
        select has_table_privilege('nails_app', 'ai_models', 'INSERT, UPDATE') as models,
               has_table_privilege('nails_app', 'fx_rates', 'INSERT, UPDATE') as rates,
               has_table_privilege('nails_app', 'system_costs', 'INSERT') as costs,
               has_table_privilege('nails_app', 'usage_events', 'UPDATE') as usage_update
        SQL);

    expect([$privileges->models, $privileges->rates, $privileges->costs, $privileges->usage_update])->toBe([true, true, true, true]);
});

it('forbids TRUNCATE of real tables to nails_app', function (string $table) {
    expect(sqlStateAsApp("truncate {$table}"))->toBe('42501');
})->with(['tenants', 'appointments', 'users', 'catalog_services']);

it('gives nails_app no TRUNCATE, REFERENCES or TRIGGER on any table of the schema and no table or schema of its own', function () {
    // Задача 1.2.8: те саме для кожної таблиці схеми, зокрема майбутніх, — з каталогу, а не переліком.
    $tables = Probe::migrator()->select(<<<'SQL'
        select c.relname as name, pg_get_userbyid(c.relowner) as owner,
               has_table_privilege('nails_app', c.oid, 'TRUNCATE') as can_truncate,
               has_table_privilege('nails_app', c.oid, 'REFERENCES') as can_reference,
               has_table_privilege('nails_app', c.oid, 'TRIGGER') as can_trigger
          from pg_class c
         where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p')
         order by c.relname
        SQL);
    $offenders = [];

    foreach ($tables as $table) {
        foreach (['can_truncate' => 'TRUNCATE', 'can_reference' => 'REFERENCES', 'can_trigger' => 'TRIGGER'] as $flag => $privilege) {
            if ($table->{$flag}) {
                $offenders[] = "{$table->name}: {$privilege}";
            }
        }

        if ($table->owner === 'nails_app') {
            $offenders[] = "{$table->name}: owned by nails_app";
        }
    }

    $schema = Probe::migrator()->selectOne("select has_schema_privilege('nails_app', 'public', 'CREATE') as can_create")->can_create;

    expect($offenders)->toBe([])
        ->and($schema)->toBeFalse()
        ->and(count($tables))->toBeGreaterThan(30);
});

/*
 * Журнал консолі оператора (задача 1.1.4): пише лише nails_ops, рядки не видаляються, а після вставки
 * змінюються тільки exit_code і finished_at. Рантайм застосунку (nails_app) журналу не бачить.
 */

it('hides ops_audit_log from nails_app', function () {
    expect(sqlStateAsApp('select count(*) from ops_audit_log'))->toBe('42501')
        ->and(sqlStateAsApp("insert into ops_audit_log (command, operator) values ('x', 'y')"))->toBe('42501')
        ->and(sqlStateAsApp('delete from ops_audit_log'))->toBe('42501');
});

it('lets nails_ops only append to ops_audit_log and close its entries', function () {
    $ops = DB::connection('pgsql_ops');
    $id = $ops->table('ops_audit_log')->insertGetId(['command' => 'tenant:create', 'operator' => 'olena']);

    $sqlStateAsOps = function (string $sql) use ($ops): ?string {
        try {
            $ops->statement($sql);

            return null;
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    };

    expect($ops->selectOne('select current_user as u')->u)->toBe('nails_ops')
        ->and($sqlStateAsOps("update ops_audit_log set exit_code = 0, finished_at = now() where id = '{$id}'"))->toBeNull()
        ->and($sqlStateAsOps("update ops_audit_log set command = 'x' where id = '{$id}'"))->toBe('42501')
        ->and($sqlStateAsOps("update ops_audit_log set operator = 'x' where id = '{$id}'"))->toBe('42501')
        ->and($sqlStateAsOps("update ops_audit_log set args = '{}' where id = '{$id}'"))->toBe('42501')
        ->and($sqlStateAsOps('delete from ops_audit_log'))->toBe('42501')
        ->and($sqlStateAsOps('truncate ops_audit_log'))->toBe('42501')
        ->and(Probe::migrator()->table('ops_audit_log')->where('id', $id)->value('exit_code'))->toBe(0);
});
