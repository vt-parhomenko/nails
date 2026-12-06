<?php

use App\Platform\Tenancy\Middleware\TenantFromSlug;
use App\Platform\Tenancy\Middleware\TenantFromToken;
use App\Platform\Tenancy\Middleware\TenantManual;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Вхідних портів немає: до PHP доходять лише запити від cloudflared через Caddy (арх. 14.1),
        // тож довіряємо X-Forwarded-Proto/For/Port від будь-якої адреси. X-Forwarded-Host не довіряємо.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Визначення тенанта (арх. 5.5).
        $middleware->alias([
            'tenant.token' => TenantFromToken::class,
            'tenant.manual' => TenantManual::class,
            'tenant.slug' => TenantFromSlug::class,
        ]);

        // Тенант за slug — до автентифікації (токен Mini App належить ChannelIdentity під RLS);
        // тенант за токеном — одразу після неї. В обох випадках раніше за SubstituteBindings,
        // тож прив'язка моделей маршруту працює вже в контексті тенанта.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: TenantFromSlug::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: TenantFromToken::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: TenantManual::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
