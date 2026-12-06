<?php

/*
 * Черги (арх. 9.4). Обидва з'єднання живуть на redis-queue; retry_after задається
 * на рівні з'єднання, тому для довгих задач є окреме з'єднання redis-long.
 * after_commit = true: задачі, поставлені в транзакції, йдуть у чергу лише після коміту.
 * Supervisor-и й черги — у config/horizon.php.
 */

return [

    'default' => env('QUEUE_CONNECTION', 'redis'),

    'connections' => [

        'sync' => [
            'driver' => 'sync',
        ],

        // fast: webhooks, notifications, default.
        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'default',
            'retry_after' => 90,
            'block_for' => null,
            'after_commit' => true,
        ],

        // sms, ai-master, ai-client, ai-guard, media, ai-maint, low.
        'redis-long' => [
            'driver' => 'redis',
            'connection' => 'default',
            'queue' => 'low',
            'retry_after' => 360,
            'block_for' => null,
            'after_commit' => true,
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'job_batches',
    ],

    // failed_jobs можуть містити ПД: чистимо через 14 днів (арх. 9.6).
    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_CONNECTION', 'pgsql'),
        'table' => 'failed_jobs',
    ],

];
