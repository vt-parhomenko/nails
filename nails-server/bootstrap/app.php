<?php

use App\Platform\Http\Middleware\AddContentSecurityPolicy;
use App\Platform\Http\Middleware\EnsureIdempotency;
use App\Platform\Http\Middleware\EnsureSupportedAppVersion;
use App\Platform\Http\Middleware\PreventCaching;
use App\Platform\Http\Middleware\ProtectSecretUrl;
use App\Platform\Http\Middleware\RequireIfMatch;
use App\Platform\Http\ProblemRenderer;
use App\Platform\Tenancy\Middleware\TenantFromChannelAccount;
use App\Platform\Tenancy\Middleware\TenantFromManageCode;
use App\Platform\Tenancy\Middleware\TenantFromSlug;
use App\Platform\Tenancy\Middleware\TenantFromToken;
use App\Platform\Tenancy\Middleware\TenantManual;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Публічні сторінки клієнтів (/{slug}/book тощо, арх. 11.3) — окрема група без сесії, cookies і CSRF.
        then: function (): void {
            Route::middleware('public')->group(base_path('routes/public.php'));

            // Вебхуки каналів (задача 2.1.1, арх. 7.6): без сесії й CSRF, тенант — за акаунтом в адресі.
            Route::group([], base_path('routes/webhooks.php'));

            // Evals агента майстра (арх. 8.10, задача 1.5.7): /internal/ai-eval/* існує лише в середовищі eval.
            if (app()->environment('eval')) {
                require base_path('routes/internal.php');
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Вхідних портів немає: до PHP доходять лише запити від cloudflared через Caddy (арх. 14.1),
        // тож довіряємо X-Forwarded-Proto/For/Port від будь-якої адреси. X-Forwarded-Host не довіряємо.
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Сторінки входу немає (вхід — лише API, адмінка — етап 3), тож гостей нікуди не перенаправляємо:
        // неавтентифікований запит до API отримує 401 problem+json і без заголовка Accept: application/json.
        $middleware->redirectGuestsTo(fn () => null);

        // Публічні сторінки (routes/public.php): прив'язка моделей маршруту й Content-Security-Policy з хешами inline-коду
        // (задача 1.3.4). Групи web (сесія, cookies, CSRF) тут немає: HTML кешується на edge і не може містити нічого
        // персонального (арх. 11.3).
        $middleware->group('public', [SubstituteBindings::class, AddContentSecurityPolicy::class]);

        $middleware->alias([
            // Визначення тенанта (арх. 5.5).
            'tenant.token' => TenantFromToken::class,
            'tenant.manual' => TenantManual::class,
            'tenant.slug' => TenantFromSlug::class,
            'tenant.manage_code' => TenantFromManageCode::class,
            'tenant.channel_account' => TenantFromChannelAccount::class,
            // Мінімальна збірка Android-застосунку (арх. 7.1).
            'api.version' => EnsureSupportedAppVersion::class,
            // Idempotency-Key і повтор збереженої відповіді (арх. 7.8): idempotent:{scope}.
            'idempotent' => EnsureIdempotency::class,
            // Cache-Control: no-store на будь-якій відповіді, з будь-яким методом і статусом (арх. 7.13).
            'no.store' => PreventCaching::class,
            // Секрет у шляху (/b/{code}, арх. 11.5): no-store, Referrer-Policy: no-referrer і noindex на будь-якій відповіді.
            'secret.url' => ProtectSecretUrl::class,
            // Оптимістичне блокування: If-Match з версією ресурсу, інакше 428 (арх. 7.1).
            'if.match' => RequireIfMatch::class,
            // Abilities токенів Sanctum: abilities:staff пускає лише токен майстра (арх. 7.3).
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
        ]);

        // Перевірка версії застосунку — раніше за автентифікацію: стара збірка з простроченим токеном отримає 426.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: EnsureSupportedAppVersion::class);

        // Тенант за slug — до автентифікації (токен Mini App належить ChannelIdentity під RLS);
        // тенант за токеном — одразу після неї. В обох випадках раніше за SubstituteBindings,
        // тож прив'язка моделей маршруту працює вже в контексті тенанта.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: TenantFromSlug::class);
        // no.store — найзовнішній: крізь нього проходять і відповіді-помилки tenant.slug, throttle та idempotent,
        // і повтор збереженої відповіді.
        $middleware->prependToPriorityList(before: TenantFromSlug::class, prepend: PreventCaching::class);
        $middleware->prependToPriorityList(before: PreventCaching::class, prepend: ProtectSecretUrl::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: TenantFromToken::class);
        $middleware->appendToPriorityList(after: AuthenticatesRequests::class, append: TenantManual::class);

        // Ключ ідемпотентності пишеться в транзакції тенанта (після tenant.*) і лише для запитів, що пройшли ліміт.
        $middleware->appendToPriorityList(after: ThrottleRequests::class, append: EnsureIdempotency::class);
        // Тенант за кодом посилання керування (/b/{code}) — після ліміту: перебір кодів рахується до звернення до БД.
        $middleware->appendToPriorityList(after: ThrottleRequests::class, append: TenantFromManageCode::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->is('webhooks/*') || $request->expectsJson(),
        );

        // Усі помилки /api/* — application/problem+json з машинним кодом (арх. 7.1, 7.11).
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));
    })->create();
