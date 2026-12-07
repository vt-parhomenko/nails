<?php

use Illuminate\Support\Str;

/*
 * З'єднання з БД (арх. 5.1, 5.4, 14.2). Ролі створює docker/postgres/initdb/01-roles.sql.
 *
 * - pgsql — рантайм застосунку під роллю nails_app (NOBYPASSRLS): усі тенантні дані лише через
 *   App\Platform\Tenancy\TenantDb, який ставить app.tenant_id у межах транзакції.
 * - pgsql_audit — друге з'єднання під тією самою nails_app з власною короткою транзакцією:
 *   аудит, що має пережити відкат запиту з 4xx (TenantDb::audit()).
 * - pgsql_migrator — міграції (DDL) під nails_migrator. Креди є лише в одноразовому контейнері migrate
 *   (env/migrator.env), у dev і в тестах.
 * - pgsql_ops — міжтенантні операції консолі оператора під nails_ops (BYPASSRLS, DML без DDL): tenant:create,
 *   catalog:seed, запис в ops_audit_log (арх. 5.5). Креди є лише в одноразовому контейнері ops (env/ops.env),
 *   у dev і в тестах. Користуватися ним можна лише через App\Platform\Tenancy\OpsDb (arch-тест).
 *
 * Усі з'єднання маскують значення параметрів у повідомленнях QueryException (mask_bindings_in_exception_messages).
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
    'username' => env('DB_USERNAME', 'nails_app'),
    'password' => env('DB_PASSWORD', ''),
    'charset' => 'utf8',
    'prefix' => '',
    'prefix_indexes' => true,
    'search_path' => 'public',
    'sslmode' => env('DB_SSLMODE', 'prefer'),
    // SQL у повідомленні QueryException — з плейсхолдерами, без значень: інакше ім'я й телефон клієнта
    // потрапили б у журнал разом із винятком (загальний критерій 7 плану, арх. 14.5).
    'mask_bindings_in_exception_messages' => true,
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

        'pgsql_audit' => $pgsql,

        'pgsql_migrator' => array_merge($pgsql, [
            'url' => env('DB_MIGRATOR_URL'),
            'username' => env('DB_MIGRATOR_USERNAME', 'nails_migrator'),
            'password' => env('DB_MIGRATOR_PASSWORD', ''),
        ]),

        'pgsql_ops' => array_merge($pgsql, [
            'url' => env('DB_OPS_URL'),
            'username' => env('DB_OPS_USERNAME', 'nails_ops'),
            'password' => env('DB_OPS_PASSWORD', ''),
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
