<?php

namespace Tests\Support\Concurrency;

use Closure;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Справді паралельні HTTP-запити для тестів гонок (задача 1.1.6, арх. 6.6 «Гонка»): кожен запит — окремий процес PHP
 * (http-request.php) з власним застосунком і з'єднаннями з БД, тож транзакції конкурують у PostgreSQL по-справжньому.
 *
 * Дані тесту мають бути закомічені (Seed пише через pgsql_migrator без транзакції), процеси працюють з тією самою
 * тестовою БД (DB_DATABASE поточного процесу Pest).
 */
final class ParallelRequests
{
    /**
     * @param  list<array{method: string, uri: string, headers?: array<string, string>, body?: array<string, mixed>|null}>  $requests
     * @param  (Closure(): void)|null  $whileRunning  виконується, поки процеси працюють (наприклад, відпускає бар'єр)
     * @return list<array{status: int, headers: array<string, string|null>, body: mixed}> у порядку запитів
     */
    public static function run(array $requests, ?Closure $whileRunning = null, int $timeoutSeconds = 60): array
    {
        $root = dirname(__DIR__, 3);
        $env = [
            'APP_ENV' => 'testing',
            'DB_DATABASE' => (string) config('database.connections.pgsql.database'),
            'CACHE_STORE' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'LOG_CHANNEL' => 'null',
        ];

        $processes = array_map(function (array $request) use ($root, $env, $timeoutSeconds): Process {
            $process = new Process(
                [PHP_BINARY, $root.'/tests/Support/Concurrency/http-request.php', json_encode([
                    'method' => $request['method'],
                    'uri' => $request['uri'],
                    'headers' => $request['headers'] ?? [],
                    'body' => $request['body'] ?? null,
                ], JSON_THROW_ON_ERROR)],
                $root,
                $env,
                timeout: $timeoutSeconds,
            );
            $process->start();

            return $process;
        }, $requests);

        if ($whileRunning !== null) {
            $whileRunning();
        }

        return array_map(function (Process $process): array {
            $process->wait();

            if (! $process->isSuccessful()) {
                throw new RuntimeException("Request process failed:\n".$process->getErrorOutput().$process->getOutput());
            }

            /** @var array{status: int, headers: array<string, string|null>, body: mixed} $result */
            $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

            return $result;
        }, $processes);
    }

    /**
     * Чекає, доки в PostgreSQL з'явиться щонайменше $count неотриманих блокувань (сесій, що чекають): advisory-lock
     * бар'єра, який тримає тест, або рядка, вставленого іншою транзакцією ($locktype = null — будь-якого типу).
     */
    public static function waitForLockWaiters(int $count, ?string $locktype = 'advisory', int $timeoutSeconds = 30): void
    {
        $deadline = microtime(true) + $timeoutSeconds;

        do {
            $waiting = (int) DB::connection('pgsql_migrator')->scalar(
                // Лише сесії цієї БД: у pest --parallel інші процеси працюють з власними nails_test_<N>.
                'select count(*) from pg_locks l join pg_stat_activity a on a.pid = l.pid
                  where not l.granted and a.datname = current_database() and (?::text is null or l.locktype = ?::text)',
                [$locktype, $locktype],
            );

            if ($waiting >= $count) {
                return;
            }

            usleep(50_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException("Expected {$count} sessions waiting for a lock, found {$waiting}.");
    }
}
