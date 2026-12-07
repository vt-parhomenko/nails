<?php

use App\Platform\Security\SentryScrubber;

/*
 * Sentry (арх. 14.5; sentry/sentry-laravel 4.31.0). Без SENTRY_LARAVEL_DSN SDK нічого не надсилає: DSN, регіон EU і
 * release задає задача 1.7.3 (Z13, акаунт замовника). Скрабер секретів і ПД (before_send, before_breadcrumb) —
 * з задачі 2.1.1 (арх. 13.2.1): токени ботів, Bearer, JWT, коди, телефони й чутливі ключі маскуються тим самим
 * SecretRedactor, що й у журналах.
 *
 * Імена клієнтів регулярним виразом не розпізнати, тож у Sentry не потрапляє нічого, де вони можуть бути: значення
 * SQL-параметрів, тіла запитів і відповідей (send_default_pii = false), промпти (спани gen_ai вимкнено).
 */
return [
    'dsn' => env('SENTRY_LARAVEL_DSN'),

    'release' => env('SENTRY_RELEASE'),

    'environment' => env('SENTRY_ENVIRONMENT'),

    'sample_rate' => (float) env('SENTRY_SAMPLE_RATE', 1.0),

    // Без значення трасування вимкнено (1.7.3 задасть 0.1, арх. 14.5).
    'traces_sample_rate' => env('SENTRY_TRACES_SAMPLE_RATE') === null ? null : (float) env('SENTRY_TRACES_SAMPLE_RATE'),

    'profiles_sample_rate' => null,

    'send_default_pii' => false,

    'enable_logs' => false,

    'before_send' => [SentryScrubber::class, 'beforeSend'],

    'before_breadcrumb' => [SentryScrubber::class, 'beforeBreadcrumb'],

    'ignore_transactions' => [
        '/up',
        '/^\/(horizon|health)(\/|$)/',
    ],

    'breadcrumbs' => [
        'logs' => true,
        'cache' => false,
        'livewire' => false,
        'sql_queries' => true,
        // Значення параметрів SQL — ПД клієнтів.
        'sql_bindings' => false,
        'queue_info' => true,
        'command_info' => true,
        // URL HTTP-запитів (Bot API — з токеном у шляху) маскує SentryScrubber::beforeBreadcrumb().
        'http_client_requests' => true,
        'notifications' => true,
    ],

    'tracing' => [
        'queue_job_transactions' => true,
        'queue_jobs' => true,
        'sql_queries' => true,
        'sql_bindings' => false,
        'sql_origin' => true,
        'sql_origin_threshold_ms' => 100,
        'views' => true,
        'livewire' => false,
        'http_client_requests' => true,
        'http_client_requests_origin' => false,
        'http_client_requests_origin_threshold_ms' => 250,
        'cache' => false,
        'redis_commands' => false,
        'redis_origin' => false,
        'notifications' => true,
        'missing_routes' => false,
        'continue_after_response' => true,
        // Спани агентів laravel/ai містять промпти й відповіді моделі — імена й телефони клієнток.
        'gen_ai' => false,
        'gen_ai_invoke_agent' => false,
        'gen_ai_chat' => false,
        'gen_ai_execute_tool' => false,
        'gen_ai_embeddings' => false,
        'gen_ai_evaluate' => false,
        'default_integrations' => true,
    ],
];
