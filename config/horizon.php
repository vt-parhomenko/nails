<?php

/*
 * Horizon: supervisor-и й черги (арх. 9.4). Усі налаштовуються з першої віхи (план 1.1.1).
 *
 * | Supervisor | Черги (у порядку пріоритету)     | Процеси | timeout / спроби                 | З'єднання  |
 * |------------|----------------------------------|---------|----------------------------------|------------|
 * | fast       | webhooks, notifications, default | 3–8     | 60 с; 5, backoff [5,30,120,600]  | redis      |
 * | sms        | sms                              | 1–3     | 150 с; 5, backoff [5,30,120,600] | redis-long |
 * | ai-master  | ai-master                        | 1–3     | 70 с; 1                          | redis-long |
 * | ai-bg      | ai-client, ai-guard              | 1–4     | 60 с; див. нижче                 | redis-long |
 * | low        | media, ai-maint, low             | 1–2     | 300 с; 3                         | redis-long |
 *
 * fast — balance=auto: у кожної черги свій пул, тож вебхуки не чекають за default.
 * Horizon рахує minProcesses на кожну чергу, тому мінімум для fast — 3 процеси. sleep = 1 с (типово 3): порожня
 * черга опитується щосекунди, щоб події realtime доходили до застосунку за 1–2 с (задача 1.2.11).
 * Решта — balance=false: один пул, черги беруться строго в порядку пріоритету,
 * кількість процесів масштабується між minProcesses і maxProcesses.
 *
 * ai-bg: tries = 2 — дефолт для ai-guard. Задачі ai-client самі задають retryUntil (5 хв)
 * і maxExceptions = 1 (арх. 8.6.1), що має пріоритет над tries воркера.
 */

$backoff = [5, 30, 120, 600];

$common = [
    'autoScalingStrategy' => 'time',
    'maxTime' => 0,
    'maxJobs' => 1000,
    'memory' => 256,
    'nice' => 0,
];

return [

    'name' => env('HORIZON_NAME'),

    'domain' => env('HORIZON_DOMAIN'),

    'path' => env('HORIZON_PATH', 'horizon'),

    // Redis-з'єднання для метаданих Horizon — redis-queue (noeviction).
    'use' => 'default',

    'prefix' => env('HORIZON_PREFIX', 'nails_horizon:'),

    'middleware' => ['web'],

    // Пороги (с) для події LongWaitDetected.
    'waits' => [
        'redis:webhooks' => 30,
        'redis:notifications' => 60,
        'redis:default' => 60,
        'redis-long:sms' => 120,
        'redis-long:ai-master' => 15,
        'redis-long:ai-client' => 60,
        'redis-long:ai-guard' => 60,
    ],

    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 10080,
        'monitored' => 10080,
    ],

    'silenced' => [],

    'silenced_tags' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    'fast_termination' => false,

    'memory_limit' => 64,

    'defaults' => [

        'fast' => [
            ...$common,
            'connection' => 'redis',
            'queue' => ['webhooks', 'notifications', 'default'],
            'balance' => 'auto',
            'minProcesses' => 1,
            'maxProcesses' => 8,
            'balanceMaxShift' => 1,
            'balanceCooldown' => 3,
            'timeout' => 60,
            'tries' => 5,
            'backoff' => $backoff,
            // Порожня черга опитується щосекунди, а не раз на 3 с (типово): у notifications — публікації realtime
            // (calendar.changed), і затримка задачі — більша частина шляху «зміна → подія в застосунку» (арх. 7.7, 9.4).
            'sleep' => 1,
        ],

        'sms' => [
            ...$common,
            'connection' => 'redis-long',
            'queue' => ['sms'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 3,
            // HTTP-таймаут TurboSMS — 120 с: відправку не обриваємо.
            'timeout' => 150,
            'tries' => 5,
            'backoff' => $backoff,
        ],

        // sleep = 1 с: порожня черга опитується щосекунди, бо хід агента — інтерактивний (задача 1.5.5, арх. 9.4).
        'ai-master' => [
            ...$common,
            'connection' => 'redis-long',
            'queue' => ['ai-master'],
            'sleep' => 1,
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 3,
            'timeout' => 70,
            'tries' => 1,
        ],

        'ai-bg' => [
            ...$common,
            'connection' => 'redis-long',
            'queue' => ['ai-client', 'ai-guard'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 4,
            'timeout' => 60,
            'tries' => 2,
        ],

        'low' => [
            ...$common,
            'connection' => 'redis-long',
            'queue' => ['media', 'ai-maint', 'low'],
            'balance' => false,
            'minProcesses' => 1,
            'maxProcesses' => 2,
            'timeout' => 300,
            'tries' => 3,
        ],

    ],

    'environments' => [

        'production' => [],

        'staging' => [],

        // Локально пам'яті мало (стек у межах ~3 ГБ): по одному процесу на supervisor.
        'local' => [
            'fast' => ['balance' => false, 'maxProcesses' => 1],
            'sms' => ['maxProcesses' => 1],
            'ai-master' => ['maxProcesses' => 1],
            'ai-bg' => ['maxProcesses' => 1],
            'low' => ['maxProcesses' => 1],
        ],

    ],

    'watch' => [
        'app',
        'bootstrap',
        'config/**/*.php',
        'database/**/*.php',
        'routes',
        'composer.lock',
    ],

];
