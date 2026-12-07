<?php

use Illuminate\Database\Connection;
use Tests\Support\Tenancy\Probe;
use Tests\Support\Tenancy\RlsCatalog;

/*
 * Арх. 5.7, п. 1: каталог БД. Перший тест має лишатися зеленим для всієї схеми (і для кожної нової
 * таблиці), решта доводять, що перевірка справді падає на типових помилках. Порушення створюються
 * в транзакції мігратора й відкочуються: DDL у PostgreSQL транзакційний.
 */

/**
 * @param  Closure(Connection): void  $ddl
 * @return list<string>
 */
function catalogViolationsWith(Closure $ddl): array
{
    $db = Probe::migrator();
    $db->beginTransaction();

    try {
        $ddl($db);

        return RlsCatalog::violations($db);
    } finally {
        $db->rollBack();
    }
}

it('finds no violations in the migrated schema', function () {
    expect(RlsCatalog::violations(Probe::migrator()))->toBe([]);
});

it('checks the tenant tables built by the migration macros', function () {
    $tables = collect(Probe::migrator()->select(
        "select relname from pg_class where relnamespace = 'public'::regnamespace and relrowsecurity and relforcerowsecurity"
    ))->pluck('relname')->sort()->values()->all();

    expect($tables)->toBe([
        'action_items', 'action_log', 'action_plans', 'agent_refs', 'agent_sessions', 'agent_steps', 'agent_turns', 'ai_feedback', 'ai_payloads', 'ai_settings', 'appointment_events', 'appointment_items', 'appointments', 'booking_rules', 'channel_accounts', 'channel_identities',
        'channel_link_tokens', 'client_aliases', 'client_consents', 'client_merges', 'clients', 'conversations',
        'credit_allowances', 'credit_balances', 'credit_daily_usage', 'credit_ledger',
        'idempotency_keys', 'inbound_events', 'messages', 'portfolio_items', 'rls_probe_comments', 'rls_probe_events', 'rls_probe_notes',
        'schedule_exception_intervals', 'schedule_exceptions', 'schedule_template_intervals', 'schedule_templates',
        'service_addons', 'service_aliases', 'service_combo_items', 'services', 'staff', 'staff_notifications', 'staff_services',
        'tenant_landing', 'tenant_slug_history', 'tenants', 'usage_events', 'voice_inputs',
    ]);
});

it('keeps every global table of the allowlist in the schema', function () {
    $tables = collect(Probe::migrator()->select(
        "select relname from pg_class where relnamespace = 'public'::regnamespace and relkind = 'r'"
    ))->pluck('relname')->all();

    expect(array_diff(RlsCatalog::GLOBAL_TABLES, $tables))->toBe([])
        ->and(array_diff(RlsCatalog::GLOBAL_TABLES_WITH_TENANT_ID, RlsCatalog::GLOBAL_TABLES))->toBe([]);
});

it('fails on a global table with tenant_id or row level security unless it is explicitly allowed', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('alter table catalog_services add column tenant_id uuid');
        $db->statement('alter table consent_documents enable row level security');
        $db->statement('alter table tenant_memberships add column extra text');
    });

    expect($violations)->toBe([
        'catalog_services: global table must not have tenant_id',
        'consent_documents: global table must not have row level security',
    ]);
});

it('fails on a non-composite foreign key from a global table to a tenant table', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('alter table tenant_memberships add constraint rls_bad_global_fk foreign key (staff_id) references staff (id)');
    });

    expect($violations)->toBe(['tenant_memberships: foreign key rls_bad_global_fk to tenant table staff must include tenant_id']);
});

it('fails on a tenant table without row level security', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create table rls_bad_plain (id uuid primary key, tenant_id uuid not null)');
    });

    expect($violations)->toContain(
        'rls_bad_plain: row level security is not enabled',
        'rls_bad_plain: row level security is not forced',
        'rls_bad_plain: policy tenant_isolation is missing',
    );
});

it('fails when row level security is enabled but not forced or has no policy', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create table rls_bad_unforced (id uuid primary key, tenant_id uuid not null)');
        $db->statement('alter table rls_bad_unforced enable row level security');
    });

    expect($violations)
        ->toContain('rls_bad_unforced: row level security is not forced', 'rls_bad_unforced: policy tenant_isolation is missing')
        ->not->toContain('rls_bad_unforced: row level security is not enabled');
});

it('fails on a table that is neither global nor tenant scoped', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create table rls_bad_orphan (id uuid primary key, note text)');
    });

    expect($violations)->toContain('rls_bad_orphan: neither in the global allowlist nor has tenant_id uuid not null');
});

it('fails on a wrong or widened policy', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create table rls_bad_policy (id uuid primary key, tenant_id uuid not null)');
        $db->statement('alter table rls_bad_policy enable row level security');
        $db->statement('alter table rls_bad_policy force row level security');
        $db->statement('create policy tenant_isolation on rls_bad_policy for select to nails_app using (tenant_id = (select app_tenant_id()))');
        $db->statement('create policy everything on rls_bad_policy for all to nails_app using (true)');
    });

    expect($violations)->toContain(
        'rls_bad_policy: policy tenant_isolation must be permissive FOR ALL TO nails_app',
        'rls_bad_policy: extra permissive policy everything widens tenant isolation',
    );
});

it('fails on a foreign key to a tenant table without tenant_id', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('alter table rls_probe_comments add constraint rls_bad_fk foreign key (note_id) references rls_probe_notes (id)');
    });

    expect($violations)->toBe(['rls_probe_comments: foreign key rls_bad_fk to tenant table rls_probe_notes must include tenant_id']);
});

it('fails on an unsafe SECURITY DEFINER function', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create function rls_bad_definer() returns int language sql security definer as $$ select 1 $$');
        $db->statement('grant execute on function rls_bad_definer() to public');
    });

    expect($violations)->toContain(
        'rls_bad_definer(): SECURITY DEFINER function must set search_path',
        'rls_bad_definer(): SECURITY DEFINER function must not be executable by PUBLIC',
    );
});

it('accepts a SECURITY DEFINER function that follows the rules', function () {
    $violations = catalogViolationsWith(function (Connection $db) {
        $db->statement('create function rls_good_definer() returns int language sql security definer set search_path = pg_catalog, public as $$ select 1 $$');
        $db->statement('grant execute on function rls_good_definer() to nails_app');
    });

    expect($violations)->toBe([]);
});
