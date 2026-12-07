<?php

use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Schema\Seed;

/*
 * Арх. 4.6, 6.5: перетин активних (pending, confirmed) записів одного майстра відсікає
 * EXCLUDE appointments_no_overlap з SQLSTATE 23P01 — незалежно від того, хто й через яке з'єднання пише.
 * Два з'єднання — pgsql і pgsql_audit, обидва під nails_app з RLS і контекстом тенанта в транзакції.
 */

beforeEach(function () {
    $this->tenant = Seed::tenant();
    $this->staff = Seed::staff($this->tenant);
    $this->otherStaff = Seed::staff($this->tenant);
    $this->client = Seed::client($this->tenant);
});

/**
 * Відкриває транзакцію тенанта на з'єднанні (як TenantDb, але без закриття — для тесту конкуренції).
 */
function beginTenantTransaction(Connection $db, string $tenantId): void
{
    $db->beginTransaction();
    $db->selectOne("select set_config('app.tenant_id', ?, true)", [$tenantId]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function bookAs(string $connection, string $tenantId, string $staffId, string $clientId, string $from, string $to, array $attributes = []): ?string
{
    return Seed::sqlState(fn () => app(TenantDb::class)->{$connection === 'pgsql' ? 'run' : 'audit'}(
        $tenantId,
        fn (Connection $db) => $db->table('appointments')->insert(Seed::appointment($tenantId, $staffId, $clientId, $from, $to, $attributes)),
    ));
}

it('rejects an overlapping active appointment of the same staff from another connection with 23P01', function () {
    expect(bookAs('pgsql', $this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02'))->toBeNull()
        ->and(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02'))->toBe('23P01')
        ->and(Seed::db()->table('appointments')->where('tenant_id', $this->tenant)->count())->toBe(1);
});

it('makes a concurrent overlapping insert wait for the first transaction and then fail with 23P01', function () {
    $first = DB::connection('pgsql');
    $second = DB::connection('pgsql_audit');

    beginTenantTransaction($first, $this->tenant);

    try {
        $first->table('appointments')->insert(Seed::appointment($this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02'));

        // Поки перша транзакція не завершилась, друга чекає на неї (а не бачить «вільний» слот).
        beginTenantTransaction($second, $this->tenant);
        $second->statement("set local lock_timeout = '300ms'");
        $waiting = Seed::sqlState(fn () => $second->table('appointments')->insert(
            Seed::appointment($this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02'),
        ));
        $second->rollBack();

        $first->commit();
    } finally {
        foreach ([$first, $second] as $db) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack(0);
            }
        }
    }

    expect($waiting)->toBe('55P03')
        ->and(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02'))->toBe('23P01');
});

it('frees the slot for a concurrent insert when the first transaction rolls back', function () {
    $first = DB::connection('pgsql');

    beginTenantTransaction($first, $this->tenant);
    $first->table('appointments')->insert(Seed::appointment($this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02'));
    $first->rollBack();

    expect(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02'))->toBeNull();
});

it('counts buffers as occupied time', function () {
    expect(bookAs('pgsql', $this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02', ['buffer_after_min' => 15]))->toBeNull()
        ->and(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 11:00+02', '2026-12-10 12:00+02'))->toBe('23P01')
        ->and(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 11:15+02', '2026-12-10 12:15+02'))->toBeNull();
});

it('allows back-to-back appointments, other staff and inactive statuses', function () {
    expect(bookAs('pgsql', $this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02'))->toBeNull()
        // Межа [): наступний запис може починатися рівно тоді, коли закінчується попередній.
        ->and(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 11:00+02', '2026-12-10 12:00+02'))->toBeNull()
        ->and(bookAs('pgsql_audit', $this->tenant, $this->otherStaff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02'))->toBeNull();

    foreach (['cancelled', 'declined', 'completed', 'no_show'] as $status) {
        expect(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02', ['status' => $status]))->toBeNull();
    }

    expect(bookAs('pgsql_audit', $this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02', ['status' => 'pending']))->toBe('23P01');
});

it('rejects restoring a cancelled appointment into an occupied slot', function () {
    $cancelled = Seed::appointment($this->tenant, $this->staff, $this->client, '2026-12-10 10:00+02', '2026-12-10 11:00+02', ['status' => 'cancelled']);
    Seed::db()->table('appointments')->insert($cancelled);

    expect(bookAs('pgsql', $this->tenant, $this->staff, $this->client, '2026-12-10 10:30+02', '2026-12-10 11:30+02'))->toBeNull();

    $restore = Seed::sqlState(fn () => app(TenantDb::class)->run(
        $this->tenant,
        fn (Connection $db) => $db->table('appointments')->where('id', $cancelled['id'])->update(['status' => 'confirmed']),
    ));

    expect($restore)->toBe('23P01');
});
