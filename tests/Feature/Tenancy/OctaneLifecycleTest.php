<?php

use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\CurrentApplication;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use Tests\Support\Tenancy\FakeSlugs;
use Tests\Support\Tenancy\Probe;

/*
 * Арх. 5.7, п. 4 на справжньому життєвому циклі воркера Octane: окремий застосунок, завантажений
 * через ApplicationFactory, як у FrankenPHP, пісочниця-клон на кожен запит, події RequestReceived/
 * RequestTerminated і ті самі з'єднання з БД між запитами. Запити йдуть по черзі через один воркер
 * (аналог --workers=1). Контрольний тест без запобіжника показує, що перевірка справді ловить витік.
 */

/**
 * @param  list<string>  $uris
 * @param  Closure(Application): void|null  $configure
 * @return list<array<string, mixed>>
 */
function runOctaneRequests(array $uris, array $slugs, ?Closure $configure = null): array
{
    $testApp = app();
    $client = new FakeClient(array_map(fn (string $uri) => Request::create($uri, 'GET', server: ['HTTP_ACCEPT' => 'application/json']), $uris));
    $worker = new FakeWorker(new ApplicationFactory(base_path()), $client);

    try {
        $worker->boot();
        $app = $worker->application();
        $app->instance(TenantSlugResolver::class, new FakeSlugs($slugs));

        CurrentApplication::set($app);
        Route::middleware('tenant.slug')->group(function () {
            Route::get('/t/{slug}/notes', fn () => Probe::snapshot());
            Route::get('/t/{slug}/explode', function () {
                DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => app(TenantContext::class)->requireTenantId(), 'body' => 'exploded']);

                throw new RuntimeException('boom');
            });
        });
        Route::get('/probe/state', fn () => Probe::snapshot());
        // Імітація багу: код поза TenantDb лишає відкриту транзакцію з тенантом.
        Route::get('/probe/leak-transaction/{tenant}', function (string $tenant) {
            DB::connection('pgsql')->beginTransaction();
            DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, true)", [$tenant]);

            return Probe::snapshot();
        });
        // Імітація багу: код ставить тенанта на рівні сесії, а не транзакції.
        Route::get('/probe/leak-session/{tenant}', function (string $tenant) {
            DB::connection('pgsql')->selectOne("select set_config('app.tenant_id', ?, false)", [$tenant]);

            return Probe::snapshot();
        });
        $app['router']->getRoutes()->refreshNameLookups();

        if ($configure !== null) {
            $configure($app);
        }

        $worker->run();

        return array_map(fn ($response) => [
            'status' => $response->getStatusCode(),
            ...(array) json_decode((string) $response->getContent(), true),
        ], $client->responses);
    } finally {
        // З'єднання воркера закриваємо (зокрема з навмисно залишеною транзакцією) і повертаємо тестовий застосунок.
        $workerApp = $worker->application();
        foreach (array_keys($workerApp['db']->getConnections()) as $name) {
            $workerApp['db']->purge($name);
        }
        CurrentApplication::set($testApp);
        Model::setConnectionResolver($testApp['db']);
        Model::setEventDispatcher($testApp['events']);
    }
}

beforeEach(function () {
    $this->a = Probe::tenant();
    $this->b = Probe::tenant();
    $this->notesA = Probe::sorted(Probe::seedNotes($this->a));
    $this->notesB = Probe::sorted(Probe::seedNotes($this->b));
    $this->slugs = ['studio-a' => $this->a, 'studio-b' => $this->b];
});

it('never carries a tenant from one Octane request into the next', function () {
    [$a, $afterA, $explode, $afterExplode, $leakTx, $afterLeakTx, $leakSession, $afterLeakSession, $b, $afterB] = runOctaneRequests([
        '/t/studio-a/notes',
        '/probe/state',
        '/t/studio-a/explode',
        '/probe/state',
        "/probe/leak-transaction/{$this->a}",
        '/probe/state',
        "/probe/leak-session/{$this->b}",
        '/probe/state',
        '/t/studio-b/notes',
        '/probe/state',
    ], $this->slugs);

    $clean = ['status' => 200, 'context' => null, 'notes' => []];
    $cleanSession = ['tenant' => '', 'level' => 0, 'server_tx' => false];

    // A бачить лише A, у транзакції з тенантом A.
    expect($a)->toMatchArray(['status' => 200, 'context' => $this->a, 'notes' => $this->notesA])
        ->and($a['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1]);

    // Після звичайного запиту — нічого, і це те саме з'єднання (інакше перевірка була б порожньою).
    expect($afterA)->toMatchArray($clean)
        ->and($afterA['session'])->toMatchArray($cleanSession)
        ->and($afterA['session']['pid'])->toBe($a['session']['pid']);

    // Виняток посеред транзакції A: 500, запис відкочено, наступний запит чистий.
    expect($explode['status'])->toBe(500)
        ->and($afterExplode)->toMatchArray($clean)
        ->and($afterExplode['session'])->toMatchArray($cleanSession)
        ->and(Probe::countAll('rls_probe_notes', $this->a))->toBe(2);

    // Баг лишив відкриту транзакцію з тенантом A — запобіжник закрив з'єднання, нове без контексту.
    expect($leakTx['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and($leakTx['notes'])->toBe($this->notesA)
        ->and($afterLeakTx)->toMatchArray($clean)
        ->and($afterLeakTx['session'])->toMatchArray($cleanSession)
        ->and($afterLeakTx['session']['pid'])->not->toBe($leakTx['session']['pid']);

    // Баг поставив тенанта B на рівні сесії — запобіжник скинув значення на тому ж з'єднанні.
    expect($leakSession['session'])->toMatchArray(['tenant' => $this->b, 'level' => 0])
        ->and($leakSession['notes'])->toBe($this->notesB)
        ->and($afterLeakSession)->toMatchArray($clean)
        ->and($afterLeakSession['session'])->toMatchArray($cleanSession)
        ->and($afterLeakSession['session']['pid'])->toBe($leakSession['session']['pid']);

    // B бачить лише B, після нього знову порожньо.
    expect($b)->toMatchArray(['status' => 200, 'context' => $this->b, 'notes' => $this->notesB])
        ->and($afterB)->toMatchArray($clean)
        ->and($afterB['session'])->toMatchArray($cleanSession);
});

it('detects the leak when the lifecycle guard is removed (control)', function () {
    [, $afterLeakTx, , $afterLeakSession] = runOctaneRequests([
        "/probe/leak-transaction/{$this->a}",
        '/probe/state',
        "/probe/leak-session/{$this->b}",
        '/probe/state',
    ], $this->slugs, function (Application $app) {
        Probe::removeLifecycleGuard($app['events'], [RequestReceived::class, RequestTerminated::class]);
    });

    // Без запобіжника наступний «чужий» запит успадковує тенанта і бачить його дані.
    expect($afterLeakTx['session'])->toMatchArray(['tenant' => $this->a, 'level' => 1])
        ->and($afterLeakTx['notes'])->toBe($this->notesA)
        ->and($afterLeakSession['session']['tenant'])->toBe($this->b);
});
