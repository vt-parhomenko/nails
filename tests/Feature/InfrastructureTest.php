<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;

it('connects to PostgreSQL 19 with migrations applied', function () {
    $version = DB::selectOne('show server_version');

    expect($version->server_version)->toStartWith('19.')
        ->and(Schema::hasTable('failed_jobs'))->toBeTrue();
});

it('keeps bind parameter values out of the PostgreSQL log', function () {
    // Повільні запити (log_min_duration_statement) інакше пишуться в журнал разом зі значеннями параметрів:
    // ім'я й телефон клієнта, що чекає на lock (арх. 14.2, 14.5).
    expect(DB::selectOne('show log_parameter_max_length')->log_parameter_max_length)->toBe('0')
        ->and(DB::selectOne('show log_parameter_max_length_on_error')->log_parameter_max_length_on_error)->toBe('0');
});

it('uses separate Redis instances for queues and cache', function (string $connection, string $policy) {
    $redis = Redis::connection($connection);

    expect($redis->ping())->toBeTruthy()
        ->and($redis->config('GET', 'maxmemory-policy'))->toBe(['maxmemory-policy' => $policy]);
})->with([
    'queues (redis-queue)' => ['default', 'noeviction'],
    'cache (redis-cache)' => ['cache', 'allkeys-lru'],
]);
