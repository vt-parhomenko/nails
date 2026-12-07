<?php

use App\Platform\Tenancy\Listeners\ResetDbOnLifecycle;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\Tenancy\Probe;

/*
 * Запобіжник життєвого циклу (арх. 5.4) напряму: які стани з'єднання він прибирає і чого не чіпає.
 * Наскрізно в циклі воркерів — OctaneLifecycleTest і TenantJobsTest.
 */

beforeEach(function () {
    $this->a = Probe::tenant();
    $this->notesA = Probe::sorted(Probe::seedNotes($this->a));
    $this->guard = app(ResetDbOnLifecycle::class);
});

it('purges a transaction opened behind Laravel\'s back with a raw BEGIN', function () {
    $before = Probe::session()['pid'];
    DB::connection('pgsql')->unprepared('begin');
    DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, true)", [$this->a]);

    expect(DB::connection('pgsql')->transactionLevel())->toBe(0)
        ->and(DB::connection('pgsql')->table('rls_probe_notes')->pluck('id')->sort()->values()->all())->toBe($this->notesA);

    $this->guard->handle(new Looping('redis', 'default'));

    expect(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false])
        ->and(Probe::session()['pid'])->not->toBe($before)
        ->and(DB::connection('pgsql')->table('rls_probe_notes')->count())->toBe(0);
});

it('purges both runtime connections when one of them leaked a transaction', function () {
    $mainPid = Probe::session()['pid'];
    DB::connection('pgsql_audit')->beginTransaction();

    $this->guard->handle(new Looping('redis', 'default'));

    expect(Probe::session('pgsql_audit'))->toMatchArray(['level' => 0, 'server_tx' => false])
        ->and(Probe::session()['pid'])->not->toBe($mainPid);
});

it('forgets the bookkeeping of the leaked transaction with its after-commit callbacks', function () {
    $pending = fn () => app('db.transactions')->getPendingTransactions()->where('connection', 'pgsql')->count();
    DB::connection('pgsql')->beginTransaction();
    DB::afterCommit(fn () => null);

    expect($pending())->toBe(1);

    $this->guard->handle(new Looping('redis', 'default'));

    expect($pending())->toBe(0);
});

it('resets a session-level tenant on the same connection', function () {
    $pid = Probe::session()['pid'];
    DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, false)", [$this->a]);

    $this->guard->handle(new Looping('redis', 'default'));

    expect(Probe::session())->toMatchArray(['tenant' => '', 'pid' => $pid]);
});

it('leaves synchronous jobs inside their caller\'s transaction alone', function () {
    DB::connection('pgsql')->beginTransaction();
    $pid = Probe::session()['pid'];

    $this->guard->handle(new JobProcessing('sync', new SyncJob(app(), '{}', 'sync', 'default')));

    expect(Probe::session())->toMatchArray(['level' => 1, 'pid' => $pid]);
    DB::connection('pgsql')->rollBack();
});

it('does not open connections that the operation never used', function () {
    DB::purge('pgsql');
    DB::purge('pgsql_audit');

    $this->guard->handle(new Looping('redis', 'default'));

    expect(DB::getConnections())->not->toHaveKeys(['pgsql', 'pgsql_audit']);
});
