<?php

namespace Tests\Support\Realtime;

use RuntimeException;

/**
 * Мінімальний клієнт SSE для тестів хаба: GET по HTTP/1.0 (без chunked — тіло йде до закриття з'єднання), заголовки
 * як у застосунку (Authorization: Bearer) чи браузера (Cookie). Хаб реєструє підписника до відправки заголовків
 * відповіді, тож після open() зі статусом 200 підписка вже діє.
 */
final class SseSubscription
{
    /** @var list<array{type: string, id: ?string, data: string}> */
    public array $events = [];

    private string $buffer = '';

    /**
     * @param  resource  $socket
     */
    private function __construct(
        private $socket,
        public readonly int $status,
        public readonly string $headers,
    ) {}

    /**
     * @param  array<string, string>  $headers
     */
    public static function open(string $url, array $headers): self
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['host'], $parts['port'], $parts['path'])) {
            throw new RuntimeException("Unsupported hub URL: {$url}");
        }

        $socket = @stream_socket_client("tcp://{$parts['host']}:{$parts['port']}", $errno, $error, 3);

        if ($socket === false) {
            throw new RuntimeException("Cannot connect to the hub: {$error}");
        }

        $target = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
        $request = "GET {$target} HTTP/1.0\r\nHost: {$parts['host']}:{$parts['port']}\r\nAccept: text/event-stream\r\n";

        foreach ($headers as $name => $value) {
            $request .= "{$name}: {$value}\r\n";
        }

        fwrite($socket, $request."\r\n");
        stream_set_timeout($socket, 5);

        $head = '';

        while (! str_contains($head, "\r\n\r\n")) {
            $chunk = fread($socket, 1);

            if ($chunk === false || $chunk === '') {
                break;
            }

            $head .= $chunk;
        }

        if (preg_match('#^HTTP/\d\.\d (\d{3})#', $head, $match) !== 1) {
            throw new RuntimeException("No HTTP response from the hub: {$head}");
        }

        stream_set_blocking($socket, false);

        return new self($socket, (int) $match[1], $head);
    }

    /**
     * Читає потік, доки $done(events) не поверне true або не мине $timeout секунд.
     *
     * @param  callable(list<array{type: string, id: ?string, data: string}>): bool  $done
     */
    public function readUntil(callable $done, float $timeout = 5.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (! $done($this->events) && microtime(true) < $deadline) {
            $read = [$this->socket];
            $write = $except = null;

            if (@stream_select($read, $write, $except, 0, 100_000) > 0) {
                $chunk = fread($this->socket, 8192);

                if ($chunk === false || ($chunk === '' && feof($this->socket))) {
                    return;
                }

                $this->buffer .= $chunk;
                $this->parse();
            }
        }
    }

    /**
     * Дані подій указаного типу (JSON).
     *
     * @return list<array<string, mixed>>
     */
    public function data(string $type): array
    {
        $found = [];

        foreach ($this->events as $event) {
            if ($event['type'] === $type) {
                $found[] = (array) json_decode($event['data'], true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $found;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    private function parse(): void
    {
        while (($end = strpos($this->buffer, "\n\n")) !== false) {
            $block = substr($this->buffer, 0, $end);
            $this->buffer = substr($this->buffer, $end + 2);

            $type = 'message';
            $id = null;
            $data = [];

            foreach (explode("\n", $block) as $line) {
                if ($line === '' || str_starts_with($line, ':')) {
                    continue; // коментар (heartbeat)
                }

                [$field, $value] = array_pad(explode(':', $line, 2), 2, '');
                $value = ltrim($value, ' ');

                match ($field) {
                    'event' => $type = $value,
                    'id' => $id = $value,
                    'data' => $data[] = $value,
                    default => null,
                };
            }

            if ($data !== []) {
                $this->events[] = ['type' => $type, 'id' => $id, 'data' => implode("\n", $data)];
            }
        }
    }
}
