<?php

use Illuminate\Support\Str;

/*
 * Кеш і rate limiting — на redis-cache (allkeys-lru). Блокування (atomic locks:
 * onOneServer, withoutOverlapping, WithoutOverlapping задач) — на redis-queue
 * (noeviction), щоб їх не витіснило під тиском пам'яті.
 */

return [

    'default' => env('CACHE_STORE', 'redis'),

    'stores' => [

        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'default',
        ],

    ],

    'prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'nails'), '_').'_cache_'),

];
