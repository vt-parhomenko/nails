<?php

use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\Exceptions\TenantMismatch;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy\Probe;
use Tests\Support\Tenancy\ProbeNote;

/*
 * Арх. 5.7, п. 2–3 на тестових таблицях: без контексту з'єднання nails_app не бачить жодного рядка,
 * тенант A не бачить, не змінює й не видаляє дані B. Перевіряємо обидва бар'єри: RLS (сирий SQL)
 * і Eloquent-скоуп BelongsToTenant.
 */

beforeEach(function () {
    $this->a = Probe::tenant();
    $this->b = Probe::tenant();
    $this->notesA = Probe::seedNotes($this->a);
    $this->notesB = Probe::seedNotes($this->b);
    Probe::migrator()->table('rls_probe_events')->insert([
        ['tenant_id' => $this->a, 'payload' => 'a'],
        ['tenant_id' => $this->b, 'payload' => 'b'],
    ]);
});

function tenantDb(): TenantDb
{
    return app(TenantDb::class);
}

describe('without tenant context', function () {
    it('sees no rows at all through nails_app', function (string $table) {
        expect(Probe::countAll($table))->toBeGreaterThan(0)
            ->and(DB::connection('pgsql')->table($table)->count())->toBe(0)
            ->and(DB::connection('pgsql_audit')->table($table)->count())->toBe(0)
            ->and(DB::connection('pgsql')->selectOne('select app_tenant_id() as t')->t)->toBeNull();
    })->with(['rls_probe_notes', 'rls_probe_events']);

    it('sees nothing inside a transaction that has no tenant either', function () {
        $count = DB::connection('pgsql')->transaction(fn (Connection $db) => $db->table('rls_probe_notes')->count());

        expect($count)->toBe(0);
    });

    it('rejects INSERT with the WITH CHECK clause', function () {
        expect(fn () => DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => $this->a, 'body' => 'x']))
            ->toThrow(QueryException::class, 'new row violates row-level security policy');
    });

    it('updates and deletes nothing', function () {
        $db = DB::connection('pgsql');

        expect($db->table('rls_probe_notes')->update(['body' => 'changed']))->toBe(0)
            ->and($db->table('rls_probe_notes')->delete())->toBe(0)
            ->and(Probe::countAll('rls_probe_notes'))->toBe(4);
    });

    it('refuses Eloquent queries instead of returning everything', function () {
        expect(fn () => ProbeNote::query()->count())->toThrow(MissingTenantContext::class)
            ->and(fn () => ProbeNote::query()->create(['body' => 'x']))->toThrow(MissingTenantContext::class);
    });
});

describe('in the context of tenant A', function () {
    it('sees only rows of A', function () {
        $ids = tenantDb()->run($this->a, fn (Connection $db) => $db->table('rls_probe_notes')->orderBy('id')->pluck('id')->all());

        expect($ids)->toEqualCanonicalizing($this->notesA);
    });

    it('cannot update or delete rows of B even by id', function () {
        [$updated, $deleted] = tenantDb()->run($this->a, fn (Connection $db) => [
            $db->table('rls_probe_notes')->where('id', $this->notesB[0])->update(['body' => 'hacked']),
            $db->table('rls_probe_notes')->where('id', $this->notesB[1])->delete(),
        ]);

        expect([$updated, $deleted])->toBe([0, 0])
            ->and(Probe::migrator()->table('rls_probe_notes')->whereIn('id', $this->notesB)->pluck('body')->all())
            ->each->toStartWith('note ');
    });

    it('cannot insert rows for B', function () {
        expect(fn () => tenantDb()->run($this->a, fn (Connection $db) => $db->table('rls_probe_notes')->insert(['tenant_id' => $this->b, 'body' => 'x'])))
            ->toThrow(QueryException::class, 'new row violates row-level security policy');

        expect(Probe::countAll('rls_probe_notes', $this->b))->toBe(2);
    });

    it('cannot move its own row to B', function () {
        expect(fn () => tenantDb()->run($this->a, fn (Connection $db) => $db->table('rls_probe_notes')->where('id', $this->notesA[0])->update(['tenant_id' => $this->b])))
            ->toThrow(QueryException::class, 'new row violates row-level security policy');
    });

    it('cannot reference a parent row of B through the composite foreign key', function () {
        // Рядок B для A невидимий, а складений FK вимагає того самого tenant_id: «підчепитися» до чужого не вийде.
        expect(fn () => tenantDb()->run($this->a, fn (Connection $db) => $db->table('rls_probe_comments')->insert([
            'tenant_id' => $this->a, 'note_id' => $this->notesB[0], 'body' => 'x',
        ])))->toThrow(QueryException::class, 'violates foreign key constraint');
    });

    it('scopes Eloquent to A and fills tenant_id on create', function () {
        [$ids, $created] = tenantDb()->run($this->a, fn () => [
            ProbeNote::query()->pluck('id')->all(),
            ProbeNote::query()->create(['body' => 'by eloquent']),
        ]);

        expect($ids)->toEqualCanonicalizing($this->notesA)
            ->and($created->tenant_id)->toBe($this->a)
            ->and(Probe::countAll('rls_probe_notes', $this->a))->toBe(3);
    });

    it('refuses an Eloquent model of another tenant', function () {
        expect(fn () => tenantDb()->run($this->a, fn () => ProbeNote::query()->create(['tenant_id' => $this->b, 'body' => 'x'])))
            ->toThrow(TenantMismatch::class);

        expect(fn () => tenantDb()->run($this->a, function () {
            $note = ProbeNote::query()->findOrFail($this->notesA[0]);
            $note->tenant_id = $this->b;
            $note->save();
        }))->toThrow(TenantMismatch::class);
    });

    it('still isolates by RLS when the Eloquent scope is removed', function () {
        $ids = tenantDb()->run($this->a, fn () => ProbeNote::query()->withoutGlobalScopes()->pluck('id')->all());

        expect($ids)->toEqualCanonicalizing($this->notesA);
    });

    it('leaves no tenant in the session or in TenantContext afterwards', function () {
        tenantDb()->run($this->a, fn (Connection $db) => $db->table('rls_probe_notes')->count());

        expect(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false])
            ->and(app(TenantContext::class)->tenantId())->toBeNull()
            ->and(DB::connection('pgsql')->table('rls_probe_notes')->count())->toBe(0);
    });
});
