<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Бінарник FrankenPHP 1.14.1 (Caddy з модулями застосунку) для тестів, що запускають справжній Caddy: хаб Mercure
 * (MercureTestHub), журнал доступу (AccessLogTest). Є в образах dev і ci, тож такі тести працюють лише в контейнері.
 */
final class FrankenPhp
{
    public static function binary(): string
    {
        foreach (['/usr/local/bin/frankenphp', '/usr/bin/frankenphp'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        throw new RuntimeException('FrankenPHP binary not found: tests that start Caddy run in the dev or ci image.');
    }

    /** Вільний порт 127.0.0.1 для тестового сервера. */
    public static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error) ?: throw new RuntimeException($error);
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** Чекає, доки сервер почне приймати з'єднання; false — не дочекалися. */
    public static function waitForPort(int $port, callable $isRunning, float $seconds = 15): bool
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline && $isRunning()) {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.2);

            if ($socket !== false) {
                fclose($socket);

                return true;
            }

            usleep(50_000);
        }

        return false;
    }
}
