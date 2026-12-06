<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

it('connects to PostgreSQL 19 with migrations applied', function () {
    $version = DB::selectOne('show server_version');

    expect($version->server_version)->toStartWith('19.')
        ->and(Schema::hasTable('failed_jobs'))->toBeTrue();
});

it('uses separate Redis instances for queues and cache', function (string $connection, string $policy) {
    $redis = Redis::connection($connection);

    expect($redis->ping())->toBeTruthy()
        ->and($redis->config('GET', 'maxmemory-policy'))->toBe(['maxmemory-policy' => $policy]);
})->with([
    'queues (redis-queue)' => ['default', 'noeviction'],
    'cache (redis-cache)' => ['cache', 'allkeys-lru'],
]);
