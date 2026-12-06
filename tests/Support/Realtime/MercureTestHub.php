<?php

namespace Tests\Support\Realtime;

use App\Platform\Realtime\MercureHub;
use Illuminate\Filesystem\Filesystem;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Справжній хаб Mercure для тестів ізоляції (арх. 5.7 п. 8, задача 1.2.11): той самий бінарник FrankenPHP 1.14.1
 * (Caddy з модулем Mercure), що й у застосунку, з тими самими директивами MercureHub::directives(), лише без PHP
 * і на випадковому порту 127.0.0.1. Один хаб на процес Pest (у --parallel — свій у кожного процесу), зупиняється
 * разом із процесом.
 */
final class MercureTestHub
{
    private static ?self $instance = null;

    private function __construct(
        private readonly Process $process,
        public readonly string $origin,
        private readonly string $directory,
    ) {}

    /**
     * @param  array<string, mixed>  $config  config('realtime')
     */
    public static function instance(array $config): self
    {
        if (self::$instance !== null && self::$instance->process->isRunning()) {
            return self::$instance;
        }

        $binary = self::binary();
        $port = self::freePort();
        $directory = sys_get_temp_dir().'/mercure-test-hub-'.getmypid();
        @mkdir($directory, 0700, true);

        $directives = MercureHub::directives($config) ?? throw new RuntimeException('Mercure keys are not configured for tests.');
        $caddyfile = implode("\n", [
            '{',
            "\tadmin off",
            "\tauto_https off",
            "\tpersist_config off",
            "\tlog {",
            "\t\tlevel ERROR",
            "\t}",
            '}',
            '',
            "http://127.0.0.1:{$port} {",
            "\tmercure ".self::block($directives, 1),
            "\trespond 404",
            '}',
            '',
        ]);
        file_put_contents($directory.'/Caddyfile', $caddyfile);

        $process = new Process(
            [$binary, 'run', '--config', $directory.'/Caddyfile', '--adapter', 'caddyfile'],
            $directory,
            [
                // Ключі хаб бере з оточення ({env.MERCURE_*_JWT_KEY}), як і в застосунку.
                'MERCURE_PUBLISHER_JWT_KEY' => (string) $config['publisher_key'],
                'MERCURE_SUBSCRIBER_JWT_KEY' => (string) $config['subscriber_key'],
                'XDG_CONFIG_HOME' => $directory.'/config',
                'XDG_DATA_HOME' => $directory.'/data',
                'HOME' => $directory,
            ],
            timeout: null,
        );
        $process->start();

        $hub = new self($process, "http://127.0.0.1:{$port}", $directory);
        $hub->waitUntilReady();

        register_shutdown_function(static fn () => $hub->stop());

        return self::$instance = $hub;
    }

    public function url(): string
    {
        return $this->origin.'/.well-known/mercure';
    }

    /** Публічну адресу підписки (subscribe_url з API) переводить на адресу тестового хаба: aud у токенах закріплено. */
    public function localize(string $subscribeUrl): string
    {
        $query = (string) parse_url($subscribeUrl, PHP_URL_QUERY);

        return $this->url().'?'.$query;
    }

    public function stop(): void
    {
        if ($this->process->isRunning()) {
            $this->process->stop(2);
        }

        (new Filesystem)->deleteDirectory($this->directory);
    }

    public function errorOutput(): string
    {
        return $this->process->getErrorOutput().$this->process->getOutput();
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 15;

        while (microtime(true) < $deadline) {
            if (! $this->process->isRunning()) {
                throw new RuntimeException("Mercure test hub exited:\n".$this->errorOutput());
            }

            $socket = @stream_socket_client(str_replace('http://', 'tcp://', $this->origin), $errno, $error, 0.2);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(50_000);
        }

        throw new RuntimeException("Mercure test hub did not start:\n".$this->errorOutput());
    }

    private static function binary(): string
    {
        foreach (['/usr/local/bin/frankenphp', '/usr/bin/frankenphp'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }

        throw new RuntimeException('FrankenPHP binary not found: the Mercure isolation test runs in the dev or ci image.');
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error) ?: throw new RuntimeException($error);
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * Блок Caddyfile з масиву директив — так само, як Octane (StartFrankenPhpCommand::buildCaddyfileBlock()).
     *
     * @param  array<string, mixed>  $directives
     */
    private static function block(array $directives, int $depth): string
    {
        $indent = str_repeat("\t", $depth + 1);
        $block = '{';

        foreach ($directives as $key => $value) {
            if ($value === false) {
                continue;
            }

            $block .= "\n".$indent.match (true) {
                $value === true => $key,
                is_array($value) => $key.' '.self::block($value, $depth + 1),
                default => $key.' '.$value,
            };
        }

        return $block."\n".str_repeat("\t", $depth).'}';
    }
}
