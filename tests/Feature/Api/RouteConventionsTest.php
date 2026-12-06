<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
 * Правила маршрутів API (задача 1.2.7), щоб нові маршрути наступних задач не загубили middleware:
 * - створення даних з арх. 7.8 — лише з idempotent:{scope};
 * - idempotent — лише в транзакції тенанта на весь запит (tenant.slug, tenant.token), не з tenant.manual;
 * - PATCH API майстра — з if.match (арх. 7.1).
 *
 * POST /agent/turns тут немає: це довгий маршрут tenant.manual (аудіо, STT), його ідемпотентність тримає
 * UNIQUE (user_id, client_turn_id) у самій Action (арх. 7.8, задача 1.5).
 */

/**
 * Маршрути арх. 7.8 з обов'язковим Idempotency-Key: «МЕТОД шлях», параметри — {}.
 *
 * @return list<string>
 */
function idempotentRouteSignatures(): array
{
    return [
        'POST api/public/v1/{}/bookings',
        'POST api/v1/appointments',
        'POST api/v1/conversations/{}/messages',
        'POST api/v1/agent/plans/{}/confirm',
    ];
}

/**
 * @return list<string>
 */
function routeSignatures(RoutingRoute $route): array
{
    $uri = preg_replace('/\{[^}]+\}/', '{}', $route->uri()) ?? $route->uri();

    return array_map(fn (string $method) => "{$method} {$uri}", $route->methods());
}

/**
 * @param  list<string>  $patterns
 */
function routeUses(RoutingRoute $route, array $patterns): bool
{
    foreach ($route->gatherMiddleware() as $middleware) {
        if (is_string($middleware) && Str::is($patterns, $middleware)) {
            return true;
        }
    }

    return false;
}

it('puts idempotent on every route that creates data per arch. 7.8', function () {
    $checked = [];
    $offenders = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach (array_intersect(routeSignatures($route), idempotentRouteSignatures()) as $signature) {
            $checked[] = $signature;

            if (! routeUses($route, ['idempotent:*'])) {
                $offenders[] = $signature;
            }
        }
    }

    expect($checked)->toContain('POST api/public/v1/{}/bookings')
        ->and($offenders)->toBe([]);
});

it('uses idempotent only inside a request-wide tenant transaction', function () {
    $offenders = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (routeUses($route, ['idempotent:*']) && (! routeUses($route, ['tenant.slug', 'tenant.token']) || routeUses($route, ['tenant.manual']))) {
            $offenders[] = implode(', ', routeSignatures($route));
        }
    }

    expect($offenders)->toBe([]);
});

it('requires If-Match on every PATCH of the master API', function () {
    $offenders = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('PATCH', $route->methods(), true) && str_starts_with($route->uri(), 'api/v1/')) {
            if (! routeUses($route, ['if.match'])) {
                $offenders[] = $route->uri();
            }
        }
    }

    expect($offenders)->toBe([]);
});
