<?php

/*
 * Realtime (арх. 7.7, спайк 1.1.S1, задача 1.2.11): хаб Mercure 1.x, вбудований у FrankenPHP (Caddy, Go — PHP-воркерів
 * не займає). Хаб вмикається, лише коли задано обидва ключі: директиви для Octane збирає App\Platform\Realtime\MercureHub
 * (RealtimeServiceProvider кладе їх у octane.mercure). Токени — OAuth 2.0 JWT access token (RFC 9068, typ at+jwt) з
 * authorization_details (RFC 9396), підписані HS256 через web-token/jwt-library.
 */

$appUrl = rtrim((string) env('APP_URL', 'http://localhost'), '/');
$publicUrl = rtrim((string) env('MERCURE_PUBLIC_URL', $appUrl.'/.well-known/mercure'), '/');

return [

    /*
     * Внутрішня адреса хаба для публікації з Horizon і artisan (HTTP POST із JWT видавця), напр.
     * http://app:8080/.well-known/mercure. Порожня — публікація лише пишеться в журнал (NullRealtimePublisher).
     */
    'hub_url' => env('MERCURE_URL'),

    /* Адреса хаба для клієнтів: Android — https://api.example.ua/.well-known/mercure (Bearer, арх. 7.2). */
    'public_url' => $publicUrl,

    /*
     * aud токенів = resource_identifier хаба. Закріплено однією адресою, тож той самий токен приймають і публічна
     * адреса (через Cloudflare), і внутрішня (http://app:8080): інакше хаб виводив би aud з адреси кожного запиту.
     */
    'audience' => env('MERCURE_AUDIENCE', $publicUrl),

    /* iss токенів = ідентифікатор блоку issuer хаба. */
    'issuer' => env('MERCURE_ISSUER', $appUrl),

    /*
     * Ключі HMAC (HS256, ≥ 32 байти; openssl rand -base64 48). Хаб читає ті самі змінні оточення плейсхолдерами
     * {env.MERCURE_*_JWT_KEY}, тож у текст Caddyfile ключі не потрапляють. Видавець (publish) і підписник (subscribe) —
     * різні ключі: токен підписника не годиться для публікації, і навпаки.
     */
    'publisher_key' => env('MERCURE_PUBLISHER_JWT_KEY'),
    'subscriber_key' => env('MERCURE_SUBSCRIBER_JWT_KEY'),

    /* Строк токена підписника (с): POST /api/v1/realtime/token (арх. 7.3) — 1 год. */
    'subscriber_ttl' => (int) env('MERCURE_SUBSCRIBER_TTL', 3600),

    /* Строк токена видавця (с): новий на кожну публікацію. */
    'publisher_ttl' => 300,

    /*
     * Префікс топіків (арх. 7.7): {topic_base}/rt/t/{tenant}/u/{user} і {topic_base}/rt/t/{tenant}/s/{staff}. Топік —
     * лише ідентифікатор (за ним нічого не віддається), тож береться публічний хост.
     */
    'topic_base' => rtrim((string) env('PUBLIC_BASE_URL', 'https://example.ua'), '/'),

    /*
     * Коментар-heartbeat у потоці SSE: Cloudflare закриває «тихе» з'єднання за proxy read timeout (100 с), OkHttp — за
     * readTimeout клієнта (арх. 7.7: ≤ 30 с).
     */
    'heartbeat' => env('MERCURE_HEARTBEAT', '25s'),

    /*
     * Cookie з токеном підписника для EventSource у веб-адмінці (етап 3). Порожньо — типова назва хаба
     * __Secure-mercure_access_token (лише HTTPS); у dev по HTTP — назва без префікса.
     */
    'cookie_name' => env('MERCURE_COOKIE_NAME'),

];
