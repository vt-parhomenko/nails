<?php

use App\Modules\Tenants\Support\DatabaseTenantSlugResolver;
use App\Platform\Http\Middleware\EnsureIdempotency;
use App\Platform\Http\Middleware\PreventCaching;
use App\Platform\Tenancy\Contracts\TenantSlugResolver;
use App\Platform\Tenancy\Middleware\TenantFromSlug;
use App\Platform\Tenancy\ResolvedSlug;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\Support\Schema\Seed;

/*
 * tenant_id_by_slug() і DatabaseTenantSlugResolver (задача 1.1.6, арх. 5.3, 5.5): SECURITY DEFINER-функція повертає
 * лише id активного тенанта, виконує її лише nails_app; модуль Tenants замінив закриту заглушку NoTenantSlugs.
 * Вимоги до самої функції (search_path, власник, без PUBLIC) перевіряє ще й RlsCatalogTest.
 */

it('finds the active tenant by slug through tenant_id_by_slug() outside any tenant transaction', function () {
    $active = Seed::tenant(['slug' => 'olena-nails']);
    Seed::tenant(['slug' => 'paused-studio', 'status' => 'suspended']);
    $resolver = app(TenantSlugResolver::class);

    expect($resolver)->toBeInstanceOf(DatabaseTenantSlugResolver::class)
        ->and($resolver->tenantIdForSlug('olena-nails'))->toBe($active)
        ->and($resolver->tenantIdForSlug('paused-studio'))->toBeNull()
        ->and($resolver->tenantIdForSlug('nobody'))->toBeNull()
        ->and(DB::connection('pgsql')->transactionLevel())->toBe(0)
        // Без контексту тенанта nails_app рядків tenants не бачить — працює лише функція.
        ->and(DB::connection('pgsql')->table('tenants')->count())->toBe(0);
});

it('does not query the database for strings that cannot be a slug', function (string $slug) {
    DB::connection('pgsql')->enableQueryLog();

    expect(app(TenantSlugResolver::class)->tenantIdForSlug($slug))->toBeNull()
        ->and(DB::connection('pgsql')->getQueryLog())->toBe([]);
})->with(['Olena', 'ab', 'admin', 'x--', "olena'; drop table tenants; --"]);

it('returns only identifiers and lets only nails_app execute the function', function () {
    $row = Seed::db()->selectOne(<<<'SQL'
        select p.prosecdef as definer,
               pg_get_function_result(p.oid) as result,
               has_function_privilege('nails_app', p.oid, 'EXECUTE') as app,
               has_function_privilege('nails_ops', p.oid, 'EXECUTE') as ops,
               p.proconfig::text as config
          from pg_proc p where p.oid = 'tenant_id_by_slug(text)'::regprocedure
        SQL);

    expect($row)->toMatchObject([
        'definer' => true,
        'result' => 'TABLE(tenant_id uuid, is_current boolean)',
        'app' => true,
        'ops' => false,
        'config' => '{"search_path=pg_catalog, public"}',
    ]);
});

it('runs the public routes behind no.store, tenant.slug, throttle and idempotency in this order', function (string $name, array $expected) {
    app(Kernel::class);
    $router = app('router');
    $route = $router->getRoutes()->getByName($name);
    $classes = collect($router->gatherRouteMiddleware($route))->map(fn (string $m) => explode(':', $m)[0])->values()->all();

    // no.store — найзовнішній, щоб і помилки внутрішніх middleware виходили з Cache-Control: no-store (арх. 7.13).
    expect($classes)->toBe($expected);
})->with([
    'bookings' => ['api.public.v1.bookings.store', [PreventCaching::class, TenantFromSlug::class, ThrottleRequests::class, EnsureIdempotency::class, SubstituteBindings::class]],
    'slots' => ['api.public.v1.availability.slots', [PreventCaching::class, TenantFromSlug::class, ThrottleRequests::class, SubstituteBindings::class]],
]);

it('finds a tenant by an old slug with its current slug, but only by the current one for the console (task 1.3.1)', function () {
    $tenant = Seed::tenant(['slug' => 'olena-studio']);
    $paused = Seed::tenant(['slug' => 'paused-now', 'status' => 'suspended']);
    Seed::db()->table('tenant_slug_history')->insert([
        ['tenant_id' => $tenant, 'slug' => 'olena-nails'],
        ['tenant_id' => $paused, 'slug' => 'paused-old'],
    ]);
    $resolver = app(TenantSlugResolver::class);

    expect($resolver->resolve('olena-nails'))->toEqual(new ResolvedSlug($tenant, 'olena-studio'))
        ->and($resolver->resolve('olena-nails')?->isCurrent('olena-nails'))->toBeFalse()
        ->and($resolver->resolve('olena-studio'))->toEqual(new ResolvedSlug($tenant, 'olena-studio'))
        ->and($resolver->resolve('paused-old'))->toBeNull()
        ->and($resolver->resolve('nobody'))->toBeNull()
        ->and($resolver->tenantIdForSlug('olena-nails'))->toBeNull()
        ->and(Seed::db()->selectOne("select * from tenant_id_by_slug('olena-nails')"))->toEqual((object) ['tenant_id' => $tenant, 'is_current' => false]);
});
