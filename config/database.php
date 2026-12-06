<?php

use Illuminate\Support\Str;

/*
 * З'єднання з БД (арх. 5.1, 14.2).
 *
 * - pgsql — рантайм застосунку. З 1.1.2 працює під роллю nails_app (без BYPASSRLS).
 * - pgsql_migrator — міграції (DDL). З 1.1.2 — роль nails_migrator; поки ролі не створено,
 *   бере ті самі креди, що й pgsql.
 *
 * Redis — два окремі інстанси з різними політиками витіснення (арх. 14.2):
 * - default — redis-queue (noeviction, AOF): черги, Horizon, блокування (locks);
 * - cache — redis-cache (allkeys-lru, без персистентності): кеш, rate limiting, OTP.
 */

$pgsql = [
    'driver' => 'pgsql',
    'url' => env('DB_URL'),
    'host' => env('DB_HOST', '127.0.0.1'),
    'port' => env('DB_PORT', '5432'),
    'database' => env('DB_DATABASE', 'nails'),
    'username' => env('DB_USERNAME', 'nails'),
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'public',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
];

$redis = static fn (string $prefix, string $defaultHost): array => [
    'url' => env("{$prefix}_URL"),
    'host' => env("{$prefix}_HOST", $defaultHost),
    'username' => env("{$prefix}_USERNAME"),
    'password' => env("{$prefix}_PASSWORD"),
    'port' => env("{$prefix}_PORT", '6379'),
    'database' => env("{$prefix}_DB", '0'),
    'max_retries' => env('REDIS_MAX_RETRIES', 3),
    'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
    'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
    'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
];

return [

    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [

        'pgsql' => $pgsql,

        'pgsql_migrator' => array_merge($pgsql, [
            'url' => env('DB_MIGRATOR_URL'),
            'username' => env('DB_MIGRATOR_USERNAME', env('DB_USERNAME', 'nails')),
            'password' => env('DB_MIGRATOR_PASSWORD', env('DB_PASSWORD', '')),
        ]),

    ],

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => 'redis',
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'nails'), '_').'_'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => $redis('REDIS_QUEUE', 'redis-queue'),

        'cache' => $redis('REDIS_CACHE', 'redis-cache'),

    ],

];
