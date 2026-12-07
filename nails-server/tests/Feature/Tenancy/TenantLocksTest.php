<?php

use App\Platform\Tenancy\TenantDb;
use App\Platform\Tenancy\TenantLocks;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\Schema\Seed;

/*
 * Advisory-lock тенанта (задача 1.1.6, арх. 6.5): запис бере спільні rules і schedule та ексклюзивний майстер-день;
 * мутації розкладу й правил (1.2.2, 1.2.3) — ексклюзивні. Перевіряємо з іншого з'єднання через pg_try_advisory_*.
 */

beforeEach(function () {
    $this->tenant = Seed::tenant();
});

/**
 * Чи вдалося б іншій сесії взяти lock зараз (і одразу відпустити).
 */
function otherSessionCanLock(string $key, bool $shared): bool
{
    $suffix = $shared ? '_shared' : '';
    $db = DB::connection('pgsql_migrator');
    $got = (bool) $db->scalar("select pg_try_advisory_lock{$suffix}(hashtextextended(?, 0))", [$key]);

    if ($got) {
        $db->select("select pg_advisory_unlock{$suffix}(hashtextextended(?, 0))", [$key]);
    }

    return $got;
}

it('holds shared rules and schedule locks and an exclusive staff-day lock until the end of the transaction', function () {
    $staff = '0193a4a0-0000-7000-8000-00000000000a';
    $tenant = $this->tenant;

    $during = app(TenantDb::class)->run($tenant, function (Connection $db) use ($tenant, $staff) {
        app(TenantLocks::class)->forBooking($db, [$staff], ['2026-12-08']);

        return [
            'rules shared' => otherSessionCanLock("{$tenant}::rules", shared: true),
            'rules exclusive' => otherSessionCanLock("{$tenant}::rules", shared: false),
            'schedule shared' => otherSessionCanLock("{$tenant}:{$staff}:schedule", shared: true),
            'schedule exclusive' => otherSessionCanLock("{$tenant}:{$staff}:schedule", shared: false),
            'same day' => otherSessionCanLock("{$tenant}:{$staff}:2026-12-08", shared: true),
            'other day' => otherSessionCanLock("{$tenant}:{$staff}:2026-12-09", shared: false),
        ];
    });

    expect($during)->toBe([
        'rules shared' => true,
        'rules exclusive' => false,
        'schedule shared' => true,
        'schedule exclusive' => false,
        'same day' => false,
        'other day' => true,
    ])->and(otherSessionCanLock("{$tenant}:{$staff}:2026-12-08", shared: false))->toBeTrue();
});

it('builds keys from the tenant of the context and refuses to lock outside a transaction', function () {
    $tenant = $this->tenant;

    $key = app(TenantDb::class)->run($tenant, fn () => app(TenantLocks::class)->key('staff-1', 'schedule'));

    expect($key)->toBe("{$tenant}:staff-1:schedule");

    app(TenantLocks::class)->forBooking(DB::connection('pgsql'), ['staff-1'], ['2026-12-08']);
})->throws(LogicException::class, 'inside a tenant transaction');
