<?php

use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\Exceptions\TenantMismatch;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Tenancy\Jobs\ExplodingTenantJob;
use Tests\Support\Tenancy\Jobs\JobProbe;
use Tests\Support\Tenancy\Jobs\LeakyTransactionJob;
use Tests\Support\Tenancy\Jobs\ManualProbeJob;
use Tests\Support\Tenancy\Jobs\ProbeSystemJob;
use Tests\Support\Tenancy\Jobs\ProbeTenantJob;
use Tests\Support\Tenancy\Jobs\SessionLeakSystemJob;
use Tests\Support\Tenancy\Jobs\UnbalancedTenantJob;
use Tests\Support\Tenancy\Probe;

/*
 * Арх. 5.7, п. 5: задача A бачить лише A, після задачі контекст порожній, TenantJob без tenantId
 * не виконується. Задачі виконує справжній воркер Horizon (horizon:work на з'єднанні redis) у процесі
 * тесту: той самий цикл Worker з подіями Looping/JobProcessing і скиданням scoped-екземплярів,
 * ті самі з'єднання з БД між задачами, що й у продакшн-воркері.
 */

beforeEach(function () {
    JobProbe::reset();
    $this->a = Probe::tenant();
    $this->b = Probe::tenant();
    $this->notesA = Probe::sorted(Probe::seedNotes($this->a));
    $this->notesB = Probe::sorted(Probe::seedNotes($this->b));
    $this->queue = 'tenancy-test-'.Str::random(12);
});

/**
 * @param  list<object>  $jobs
 */
function workThroughHorizon(string $queue, array $jobs): int
{
    foreach ($jobs as $job) {
        Queue::connection('redis')->pushOn($queue, $job);
    }

    return Artisan::call('horizon:work', [
        'connection' => 'redis',
        '--queue' => $queue,
        '--stop-when-empty' => true,
        '--sleep' => 0,
        '--tries' => 1,
        '--memory' => 1024,
    ]);
}

it('isolates consecutive Horizon jobs of different tenants, even after buggy jobs', function () {
    $exit = workThroughHorizon($this->queue, [
        new ProbeTenantJob($this->a, 'a'),
        new ProbeSystemJob('after-a'),
        new LeakyTransactionJob($this->a),
        new ProbeSystemJob('after-leaky'),
        new SessionLeakSystemJob($this->b),
        new ProbeSystemJob('after-session-leak'),
        new ExplodingTenantJob($this->a),
        new ProbeSystemJob('after-exploding'),
        new UnbalancedTenantJob($this->a),
        new ProbeSystemJob('after-unbalanced'),
        new ProbeTenantJob($this->b, 'b'),
        new ProbeSystemJob('after-b'),
    ]);

    $seen = JobProbe::$seen;
    $clean = ['context' => null, 'actor' => null, 'notes' => []];
    $cleanSession = ['tenant' => '', 'level' => 0, 'server_tx' => false];

    expect($exit)->toBe(0)
        ->and(array_keys($seen))->toBe([
            'a', 'after-a', 'leaky', 'after-leaky', 'after-session-leak', 'after-exploding', 'after-unbalanced', 'b', 'after-b',
        ]);

    // Задача A — у транзакції тенанта A, бачить лише A.
    expect($seen['a'])->toMatchArray(['context' => $this->a, 'notes' => $this->notesA])
        ->and($seen['a']['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1]);

    foreach (['after-a', 'after-leaky', 'after-session-leak', 'after-exploding', 'after-unbalanced', 'after-b'] as $label) {
        expect($seen[$label])->toMatchArray($clean)
            ->and($seen[$label]['session'])->toMatchArray($cleanSession);
    }

    // Те саме з'єднання між звичайними задачами (перевірка не порожня); після витоку транзакції — нове.
    expect($seen['after-a']['session']['pid'])->toBe($seen['a']['session']['pid'])
        ->and($seen['leaky']['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and($seen['leaky']['notes'])->toBe($this->notesA)
        ->and($seen['after-leaky']['session']['pid'])->not->toBe($seen['leaky']['session']['pid']);

    // Задачі, що впали (виняток, незакрита вкладена транзакція), нічого не залишили; B бачить лише B.
    expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(2)
        ->and(Probe::migrator()->table('failed_jobs')->count())->toBe(2)
        ->and($seen['b'])->toMatchArray(['context' => $this->b, 'notes' => $this->notesB]);

    expect(app(TenantContext::class)->tenantId())->toBeNull();
});

it('detects the leak when the lifecycle guard is removed (control)', function () {
    Probe::removeLifecycleGuard(app('events'), [Looping::class, JobProcessing::class]);

    workThroughHorizon($this->queue, [
        new LeakyTransactionJob($this->a),
        new ProbeSystemJob('after-leaky'),
    ]);

    // Без запобіжника задача без тенанта успадковує транзакцію A і бачить дані A.
    expect(JobProbe::$seen['after-leaky']['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and(JobProbe::$seen['after-leaky']['notes'])->toBe($this->notesA);

    DB::purge('pgsql');
});

it('does not run a TenantJob without a tenant and fails it at once', function (?string $tenant) {
    $exit = workThroughHorizon($this->queue, [
        new ProbeTenantJob($tenant, 'without-tenant'),
        new ProbeSystemJob('after'),
    ]);

    $failed = Probe::migrator()->table('failed_jobs')->get();

    expect($exit)->toBe(0)
        ->and(JobProbe::$seen)->not->toHaveKey('without-tenant')
        ->and(JobProbe::$seen['after'])->toMatchArray(['context' => null, 'notes' => []])
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]->queue)->toBe($this->queue)
        ->and($failed[0]->exception)->toContain(MissingTenantContext::class);
})->with(['null' => null, 'empty' => '', 'not a uuid' => 'tenant-a']);

it('gives a manual-mode job only the context and short TenantDb::run blocks', function () {
    workThroughHorizon($this->queue, [new ManualProbeJob($this->a), new ProbeSystemJob('after')]);

    expect(JobProbe::$seen['manual-outside'])->toMatchArray(['context' => $this->a, 'notes' => []])
        ->and(JobProbe::$seen['manual-outside']['session'])->toMatchArray(['tenant' => '', 'level' => 0])
        ->and(JobProbe::$seen['manual-inside'])->toMatchArray(['context' => $this->a, 'notes' => $this->notesA])
        ->and(JobProbe::$seen['manual-inside']['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and(JobProbe::$seen['after'])->toMatchArray(['context' => null, 'notes' => []]);
});

describe('synchronous dispatch', function () {
    it('runs a TenantJob in its tenant and clears the context afterwards', function () {
        ProbeTenantJob::dispatchSync($this->a, 'sync-a');

        expect(JobProbe::$seen['sync-a'])->toMatchArray(['context' => $this->a, 'notes' => $this->notesA])
            ->and(Probe::snapshot())->toMatchArray(['context' => null, 'notes' => []])
            ->and(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0]);
    });

    it('throws instead of running a TenantJob without a tenant', function () {
        expect(fn () => ProbeTenantJob::dispatchSync(null, 'sync-none'))->toThrow(MissingTenantContext::class)
            ->and(JobProbe::$seen)->toBe([]);
    });

    it('joins the transaction of the same tenant and refuses another tenant', function () {
        $db = app(TenantDb::class);

        $db->run($this->a, fn () => ProbeTenantJob::dispatchSync($this->a, 'nested'));

        expect(JobProbe::$seen['nested']['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
            ->and(fn () => $db->run($this->a, fn () => ProbeTenantJob::dispatchSync($this->b, 'other')))
            ->toThrow(TenantMismatch::class)
            ->and(JobProbe::$seen)->not->toHaveKey('other');
    });
});
