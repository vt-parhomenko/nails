<?php

use App\Platform\Tenancy\Contracts\MembershipResolver;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\Middleware\TenantFromSlug;
use App\Platform\Tenancy\Middleware\TenantFromToken;
use App\Platform\Tenancy\Middleware\TenantManual;
use App\Platform\Tenancy\Support\DenyAllMemberships;
use App\Platform\Tenancy\Support\NoTenantSlugs;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Tenancy\FakeMemberships;
use Tests\Support\Tenancy\FakeSlugs;
use Tests\Support\Tenancy\FakeToken;
use Tests\Support\Tenancy\FakeTokenUser;
use Tests\Support\Tenancy\Probe;

/*
 * Визначення тенанта в HTTP (арх. 5.5) і послідовні запити різних тенантів в одному екземплярі
 * застосунку (арх. 5.7, п. 4). Повний життєвий цикл воркера Octane — OctaneLifecycleTest.
 */

beforeEach(function () {
    $this->a = Probe::tenant();
    $this->b = Probe::tenant();
    $this->notesA = Probe::seedNotes($this->a);
    $this->notesB = Probe::seedNotes($this->b);

    $this->userA = new FakeTokenUser('user-a', new FakeToken($this->a));
    $this->userB = new FakeTokenUser('user-b', new FakeToken($this->b));

    $this->memberships = new FakeMemberships([
        'user-a' => [$this->a => 'membership-a'],
        'user-b' => [$this->b => 'membership-b'],
    ]);
    $this->app->instance(MembershipResolver::class, $this->memberships);
    $this->app->instance(TenantSlugResolver::class, new FakeSlugs(['studio-a' => $this->a, 'studio-b' => $this->b]));

    Route::middleware('tenant.token')->group(function () {
        Route::get('/_test/token/state', fn () => Probe::snapshot());
        Route::post('/_test/token/notes/{status}', function (int $status) {
            DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => app(TenantContext::class)->requireTenantId(), 'body' => 'posted']);

            return response()->json(Probe::snapshot(), $status);
        });
        Route::post('/_test/token/explode', function () {
            DB::connection('pgsql')->table('rls_probe_notes')->insert(['tenant_id' => app(TenantContext::class)->requireTenantId(), 'body' => 'exploded']);

            throw new RuntimeException('boom');
        });
    });

    Route::middleware('tenant.manual')->get('/_test/manual/state', fn () => [
        'outside' => Probe::snapshot(),
        'inside' => app(TenantDb::class)->run(app(TenantContext::class)->requireTenantId(), fn () => Probe::snapshot()),
    ]);

    Route::middleware('tenant.slug')->get('/_test/public/{slug}/state', fn () => Probe::snapshot());

    Route::get('/_test/state', fn () => Probe::snapshot());
});

describe('tenant.token', function () {
    it('runs the request in one transaction of the token tenant', function () {
        $this->actingAs($this->userA)->getJson('/_test/token/state')
            ->assertOk()
            ->assertJson([
                'context' => $this->a,
                'actor' => 'membership-a',
                'session' => ['tenant' => $this->a, 'level' => 1, 'server_tx' => true],
            ])
            ->assertJsonPath('notes', Probe::sorted($this->notesA));
    });

    it('checks the membership inside the tenant transaction', function () {
        $this->actingAs($this->userA)->getJson('/_test/token/state')->assertOk();

        expect($this->memberships->calls)->toBe([['tenant' => $this->a, 'session_tenant' => $this->a]]);
    });

    it('denies a token whose user is not an active member of its tenant', function () {
        $intruder = new FakeTokenUser('user-b', new FakeToken($this->a));

        $this->actingAs($intruder)->postJson('/_test/token/notes/201')->assertForbidden();

        expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(2);
    });

    it('denies everyone while no membership resolver is registered', function () {
        $this->app->forgetInstance(MembershipResolver::class);
        $this->app->offsetUnset(MembershipResolver::class);
        $this->app->bind(MembershipResolver::class, DenyAllMemberships::class);

        $this->actingAs($this->userA)->getJson('/_test/token/state')->assertForbidden();
    });

    it('requires an authenticated user with a tenant-bound token', function (?string $tokenTenant) {
        $this->actingAs(new FakeTokenUser('user-a', new FakeToken($tokenTenant)))
            ->getJson('/_test/token/state')
            ->assertUnauthorized();
    })->with(['no tenant' => null, 'not a uuid' => 'tenant-a']);

    it('rejects a guest', function () {
        $this->getJson('/_test/token/state')->assertUnauthorized();
    });

    it('commits below 400 and rolls back from 400', function () {
        $this->actingAs($this->userA)->postJson('/_test/token/notes/201')->assertCreated();
        $this->actingAs($this->userA)->postJson('/_test/token/notes/422')->assertUnprocessable();

        expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(3);
    });
});

describe('sequential requests of different tenants', function () {
    it('leaves neither session nor context tenant between requests', function () {
        $this->actingAs($this->userA)->getJson('/_test/token/state')->assertJsonPath('session.tenant', $this->a);

        $between = $this->getJson('/_test/state')->assertOk();

        $this->actingAs($this->userB)->getJson('/_test/token/state')
            ->assertJsonPath('session.tenant', $this->b)
            ->assertJsonPath('notes', Probe::sorted($this->notesB));

        $between->assertJson(['context' => null, 'session' => ['tenant' => '', 'level' => 0, 'server_tx' => false], 'notes' => []]);
        expect(Probe::snapshot())->toMatchArray(['context' => null, 'notes' => []]);
    });

    it('does not carry tenant A into B after an exception in the middle of A', function () {
        $this->actingAs($this->userA)->postJson('/_test/token/explode')->assertServerError();

        $this->getJson('/_test/state')
            ->assertJson(['context' => null, 'session' => ['tenant' => '', 'level' => 0, 'server_tx' => false], 'notes' => []]);

        $this->actingAs($this->userB)->getJson('/_test/token/state')
            ->assertJsonPath('session.tenant', $this->b)
            ->assertJsonPath('notes', Probe::sorted($this->notesB));

        expect(Probe::countAll('rls_probe_notes', $this->a))->toBe(2);
    });
});

describe('tenant.manual', function () {
    it('sets only the context and leaves the database to short TenantDb::run blocks', function () {
        $response = $this->actingAs($this->userA)->getJson('/_test/manual/state')->assertOk();

        $response->assertJson([
            'outside' => ['context' => $this->a, 'actor' => 'membership-a', 'session' => ['tenant' => '', 'level' => 0], 'notes' => []],
            'inside' => ['context' => $this->a, 'session' => ['tenant' => $this->a, 'level' => 1]],
        ]);
        $response->assertJsonPath('inside.notes', Probe::sorted($this->notesA));

        expect($this->memberships->calls)->toBe([['tenant' => $this->a, 'session_tenant' => $this->a]]);
    });
});

describe('tenant.slug', function () {
    it('resolves the tenant by slug and isolates its data', function () {
        $this->getJson('/_test/public/studio-b/state')
            ->assertOk()
            ->assertJson(['context' => $this->b, 'actor' => null, 'session' => ['tenant' => $this->b, 'level' => 1]])
            ->assertJsonPath('notes', Probe::sorted($this->notesB));
    });

    it('answers 404 for an unknown slug', function () {
        $this->getJson('/_test/public/nobody/state')->assertNotFound();
    });

    it('finds no slug with the closed default stub of the tenancy core', function () {
        $this->app->offsetUnset(TenantSlugResolver::class);
        $this->app->bind(TenantSlugResolver::class, NoTenantSlugs::class);

        $this->getJson('/_test/public/studio-a/state')->assertNotFound();
    });
});

it('orders tenant middleware around authentication and before route model binding', function () {
    $route = Route::middleware([SubstituteBindings::class, 'auth', 'tenant.token'])->get('/_test/order/token', fn () => null);
    $slugRoute = Route::middleware([SubstituteBindings::class, 'auth', 'tenant.slug'])->get('/_test/order/{slug}', fn () => null);
    $manualRoute = Route::middleware([SubstituteBindings::class, 'tenant.manual', 'auth'])->get('/_test/order-manual', fn () => null);

    // HTTP-ядро передає роутеру аліаси й пріоритети middleware під час створення.
    app(Kernel::class);
    $router = app('router');
    $classes = fn ($r) => collect($router->gatherRouteMiddleware($r))->map(fn (string $m) => explode(':', $m)[0])->values()->all();

    expect($classes($route))->toBe([Authenticate::class, TenantFromToken::class, SubstituteBindings::class])
        ->and($classes($slugRoute))->toBe([TenantFromSlug::class, Authenticate::class, SubstituteBindings::class])
        ->and($classes($manualRoute))->toBe([Authenticate::class, TenantManual::class, SubstituteBindings::class]);
});

it('keeps the database connection free of tenant state after the test requests', function () {
    $this->actingAs($this->userA)->getJson('/_test/token/state')->assertOk();

    expect(Probe::session())->toMatchArray(['tenant' => '', 'level' => 0, 'server_tx' => false])
        ->and(DB::connection('pgsql')->transaction(fn (Connection $db) => $db->table('rls_probe_notes')->count()))->toBe(0);
});
