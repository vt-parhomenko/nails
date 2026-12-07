<?php

use App\Platform\Tenancy\Actor;
use App\Platform\Tenancy\ActorType;
use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\Exceptions\TenantMismatch;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy\Probe;

/*
 * Контракт TenantDb (арх. 5.4): тенант живе лише в транзакції, вкладення — лише з тим самим тенантом,
 * wrapRequest комітить при статусі < 400, pgsql_audit переживає відкат основної транзакції.
 */

beforeEach(function () {
    $this->a = Probe::tenant();
    $this->b = Probe::tenant();
    $this->db = app(TenantDb::class);
    $this->context = app(TenantContext::class);
});

it('binds the tenant only inside its transaction', function () {
    $inside = $this->db->run($this->a, fn () => Probe::session());

    expect($inside)->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false]);
});

it('allows nesting only with the same tenant', function () {
    $nested = $this->db->run($this->a, fn () => $this->db->run($this->a, fn () => Probe::session()));

    expect($nested)->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and(fn () => $this->db->run($this->a, fn () => $this->db->run($this->b, fn () => null)))
        ->toThrow(TenantMismatch::class);
});

it('refuses to join a transaction opened without a tenant', function () {
    expect(fn () => DB::connection('pgsql')->transaction(fn () => $this->db->run($this->a, fn () => null)))
        ->toThrow(TenantMismatch::class);
});

it('rolls back and clears the tenant when the callback throws', function () {
    expect(fn () => $this->db->run($this->a, function (Connection $db) {
        $db->table('rls_probe_notes')->insert(['tenant_id' => $this->a, 'body' => 'lost']);

        throw new RuntimeException('boom');
    }))->toThrow(RuntimeException::class, 'boom');

    expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
        ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0])
        ->and($this->context->tenantId())->toBeNull();
});

it('rolls back everything instead of committing when a nested transaction is left open', function () {
    expect(fn () => $this->db->run($this->a, function (Connection $db) {
        $db->table('rls_probe_notes')->insert(['tenant_id' => $this->a, 'body' => 'unbalanced']);
        $db->beginTransaction();
    }))->toThrow(LogicException::class, 'nested transaction was left open');

    expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
        ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false]);
});

it('rejects tenant ids that are not canonical UUIDs', function (string $tenantId) {
    expect(fn () => $this->db->run($tenantId, fn () => null))->toThrow(MissingTenantContext::class);
})->with([
    'empty' => '',
    'garbage' => "'; drop table rls_probe_notes; --",
    'uppercase' => '0190A0B2-7C3D-7E4F-8A5B-6C7D8E9F0A1B',
]);

it('sets TenantContext for the duration of run and restores it afterwards', function () {
    $seen = $this->db->run($this->a, fn () => [$this->context->tenantId(), $this->context->actor()?->type]);

    expect($seen)->toBe([$this->a, ActorType::System])
        ->and($this->context->tenantId())->toBeNull();
});

it('keeps a context set by the caller and refuses another tenant', function () {
    $this->context->set($this->a, Actor::membership('m-1'));

    $this->db->run($this->a, fn () => null);

    expect($this->context->tenantId())->toBe($this->a)
        ->and($this->context->actor()?->id)->toBe('m-1')
        ->and(fn () => $this->db->run($this->b, fn () => null))->toThrow(TenantMismatch::class);
});

/**
 * Обробник «запиту»: пише нотатку під nails_app (у транзакції wrapRequest) і повертає заданий статус.
 */
function insertNoteAndRespond(string $tenantId, int $status): Closure
{
    return function () use ($tenantId, $status): Response {
        DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => $tenantId, 'body' => "status {$status}"]);

        return new Response('', $status);
    };
}

describe('wrapRequest', function () {
    it('commits responses below 400', function (int $status) {
        $response = $this->db->wrapRequest($this->a, Request::create('/'), insertNoteAndRespond($this->a, $status));

        expect($response->getStatusCode())->toBe($status)
            ->and(Probe::countAll('rls_probe_notes', $this->a))->toBe(1)
            ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0]);
    })->with([200, 201, 302]);

    it('rolls back responses from 400', function (int $status) {
        $response = $this->db->wrapRequest($this->a, Request::create('/'), insertNoteAndRespond($this->a, $status));

        expect($response->getStatusCode())->toBe($status)
            ->and(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
            ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0]);
    })->with([400, 409, 422, 500]);

    it('rolls back and rethrows exceptions', function () {
        expect(fn () => $this->db->wrapRequest($this->a, Request::create('/'), function () {
            insertNoteAndRespond($this->a, 200)();

            throw new RuntimeException('boom');
        }))->toThrow(RuntimeException::class, 'boom');

        expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
            ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0]);
    });

    it('does not commit a request that left a nested transaction open', function () {
        expect(fn () => $this->db->wrapRequest($this->a, Request::create('/'), function () {
            DB::connection('pgsql')->beginTransaction();

            return insertNoteAndRespond($this->a, 201)();
        }))->toThrow(LogicException::class, 'nested transaction was left open');

        expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
            ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false]);
    });

    it('must open the outermost transaction', function () {
        expect(fn () => $this->db->run($this->a, fn () => $this->db->wrapRequest($this->a, Request::create('/'), fn () => new Response)))
            ->toThrow(LogicException::class, 'outermost');
    });
});

describe('pgsql_audit', function () {
    it('keeps the audit record when the request transaction rolls back', function () {
        $response = $this->db->wrapRequest($this->a, Request::create('/'), function () {
            DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => $this->a, 'body' => 'rolled back']);

            $this->db->audit($this->a, fn (Connection $audit) => $audit->table('rls_probe_events')->insert([
                'tenant_id' => $this->a, 'payload' => 'blocked client tried to book',
            ]));

            return new Response('', 422);
        });

        expect($response->getStatusCode())->toBe(422)
            ->and(Probe::countAll('rls_probe_notes', $this->a))->toBe(0)
            ->and(Probe::countAll('rls_probe_events', $this->a))->toBe(1)
            ->and(Probe::session('pgsql_audit'))->toMatchArray(['tenant' => '', 'level' => 0]);
    });

    it('uses a separate session with its own tenant binding', function () {
        [$main, $audit] = $this->db->run($this->a, fn () => [
            Probe::session(),
            $this->db->audit($this->a, fn () => Probe::session('pgsql_audit')),
        ]);

        expect($audit['pid'])->not->toBe($main['pid'])
            ->and($audit['tenant'])->toBe($this->a)
            ->and(fn () => $this->db->run($this->a, fn () => $this->db->audit($this->b, fn () => null)))
            ->toThrow(TenantMismatch::class);
    });
});
