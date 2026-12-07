<?php

use App\Platform\Http\OpenApi\MergeProblemResponses;
use App\Platform\Http\OpenApi\MiddlewareResponses;
use App\Platform\Http\OpenApi\ProblemResponses;
use Dedoc\Scramble\Http\Middleware\RestrictedDocsAccess;
use Dedoc\Scramble\SecurityDocumentation\MiddlewareAuthSecurityStrategy;

/*
 * Генерація контракту openapi/openapi.json (dedoc/scramble 0.13.55, dev-залежність; арх. 2.1, 7.1, 14.6).
 *
 *   php artisan scramble:export          # оновити openapi/openapi.json (комітиться)
 *
 * CI-джоб openapi генерує файл заново й падає, якщо він відрізняється від закоміченого.
 *
 * У прод-образі пакета немає, а цей файл там теж завантажується (config:cache), тож класи Scramble тут
 * згадуються лише як рядки (::class), без викликів і констант. Решту ключів бере конфіг самого пакета.
 * Значення тут не залежать від оточення: файл однаковий у dev і в CI.
 */

return [

    // Документуються всі маршрути /api/*: API майстра /api/v1 і публічний API /api/public/v1 (1.1.6).
    'api_path' => 'api',

    'api_domain' => null,

    'export_path' => 'openapi/openapi.json',

    'info' => [
        'version' => '1.0.0',
        'description' => <<<'MD'
            API майстра (`/v1`, Android, хост `api.example.ua`) і публічний API сторінки запису
            (`/public/v1/{slug}`, хост `example.ua`, без автентифікації).

            - Автентифікація API майстра — Bearer-токен із `POST /v1/auth/token`.
            - Публічний запис вимагає заголовок `Idempotency-Key` і токен Cloudflare Turnstile.
            - Android надсилає `X-App-Version: <versionCode>`; застарілі збірки отримують 426 `app_update_required`.
            - Помилки — `application/problem+json` з машинним полем `code`; помилки валідації — у `errors`.
            - Моменти — ISO 8601 у зсуві часового поясу тенанта, дати — `YYYY-MM-DD`, гроші — копійки + `currency`.
            - Списки записів — курсорні сторінки `{data, meta.next_cursor}`; довідникові списки (послуги, довідник,
              послуги майстра) — увесь список одразу, `{data: […]}`.
            - Ідентифікатори в шляху — UUID у нижньому регістрі, як їх віддає API.
            MD,
    ],

    'ui' => [
        'title' => 'Nails API',
    ],

    // Тимчасовий домен example.ua (арх. 7.2); замінити, коли замовник надасть домен.
    'servers' => [
        'API майстра' => 'https://api.example.ua/api',
        'Публічний API' => 'https://example.ua/api',
    ],

    // Документація в браузері (/docs/api) — лише в dev (APP_ENV=local): у прод-образі пакета немає.
    'middleware' => [
        'web',
        RestrictedDocsAccess::class,
    ],

    'extensions' => [
        ProblemResponses::class,
        MiddlewareResponses::class,
        // Останнім: зводить відповіді з однаковим статусом в одну з усіма можливими code.
        MergeProblemResponses::class,
    ],

    // Bearer для маршрутів з auth:sanctum, решта (вхід) — без автентифікації.
    'security_strategy' => [MiddlewareAuthSecurityStrategy::class, ['middleware' => ['auth:sanctum']]],

];
