<?php

use Illuminate\Filesystem\Filesystem;
use Illuminate\Pagination\Cursor;
use Symfony\Component\Process\Process;
use Tests\Support\FrankenPhp;

/*
 * Журнал доступу Caddy (deploy/Caddyfile, арх. 14.5; загальний критерій 7 плану — у журналах немає ПД і секретів).
 *
 * Caddy пише URI кожного запиту разом із query. Тест запускає справжній FrankenPHP із блоком log сайту, узятим
 * з deploy/Caddyfile як є, і перевіряє, що в журнал не потрапляють пошук клієнтів (?q= — телефон чи ім'я), курсор
 * сторінки (base64 з ключами сортування останнього рядка: у списку клієнтів — ім'я), токен Mercure (?authorization=)
 * і код посилання керування записом у шляху (/b/{code}, задача 1.3.3) — ні в URI, ні в Referer, а решта шляху й
 * параметрів лишається для діагностики.
 */

/** Блок log сайту з deploy/Caddyfile (рядки від «\tlog {» до «\t}»). */
function caddySiteLogBlock(): string
{
    $caddyfile = (string) file_get_contents(dirname(__DIR__, 3).'/deploy/Caddyfile');

    if (preg_match('/^\tlog \{$.*?^\t\}$/ms', $caddyfile, $match) !== 1) {
        throw new RuntimeException('No site log block in deploy/Caddyfile.');
    }

    return $match[0];
}

/**
 * Надсилає запити на Caddy з блоком log з deploy/Caddyfile і повертає request.uri з журналу доступу в порядку запитів
 * і весь журнал процесу.
 *
 * @param  list<string>  $paths
 * @param  array<string, string>  $headers  заголовки кожного запиту
 * @return array{list<string>, string}
 */
function accessLog(array $paths, array $headers = []): array
{
    $port = FrankenPhp::freePort();
    $directory = sys_get_temp_dir().'/caddy-access-log-'.getmypid();
    @mkdir($directory, 0700, true);

    file_put_contents($directory.'/Caddyfile', implode("\n", [
        '{',
        "\tadmin off",
        "\tauto_https off",
        "\tpersist_config off",
        '}',
        '',
        "http://127.0.0.1:{$port} {",
        caddySiteLogBlock(),
        "\trespond 204",
        '}',
        '',
    ]));

    // Ті самі змінні, які Octane підставляє в deploy/Caddyfile (StartFrankenPhpCommand) з --log-level=info.
    $process = new Process(
        [FrankenPhp::binary(), 'run', '--config', $directory.'/Caddyfile', '--adapter', 'caddyfile'],
        $directory,
        [
            'CADDY_SERVER_LOGGER' => 'json',
            'CADDY_SERVER_LOG_LEVEL' => 'INFO',
            'XDG_CONFIG_HOME' => $directory.'/config',
            'XDG_DATA_HOME' => $directory.'/data',
            'HOME' => $directory,
        ],
        timeout: 30,
    );

    try {
        $process->start();

        if (! FrankenPhp::waitForPort($port, $process->isRunning(...))) {
            throw new RuntimeException("Caddy did not start:\n".$process->getErrorOutput());
        }

        $context = stream_context_create(['http' => [
            'header' => implode("\r\n", array_map(fn (string $name, string $value): string => "{$name}: {$value}", array_keys($headers), $headers)),
        ]]);

        foreach ($paths as $path) {
            if (@file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context) === false) {
                throw new RuntimeException("Request {$path} failed.");
            }
        }

        $uris = [];
        $output = '';
        $deadline = microtime(true) + 5;

        while (count($uris) < count($paths) && microtime(true) < $deadline) {
            usleep(50_000);
            $uris = [];
            $output = $process->getErrorOutput().$process->getOutput();

            foreach (explode("\n", $output) as $line) {
                $entry = json_decode($line, true);

                if (is_array($entry) && ($entry['msg'] ?? null) === 'handled request') {
                    $uris[] = (string) $entry['request']['uri'];
                }
            }
        }

        return [$uris, $output];
    } finally {
        $process->stop(2);
        (new Filesystem)->deleteDirectory($directory);
    }
}

it('keeps client search, page cursors and Mercure tokens out of the access log', function () {
    $clientId = '0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
    // Курсор GET /api/v1/clients: ключі сортування ClientViews (search_name, id) останнього клієнта сторінки.
    $cursor = (new Cursor(['search_name' => 'олена коваль', 'id' => $clientId]))->encode();
    $jwt = 'eyJhbGciOiJIUzI1NiIsInR5cCI6ImF0K2p3dCJ9.eyJzdWIiOiJ1In0.c2lnbmF0dXJl';

    [$uris, $output] = accessLog([
        '/api/v1/clients?q=0671230001',
        '/api/v1/clients?q='.rawurlencode('Лєна'),
        '/api/v1/clients?cursor='.$cursor,
        '/.well-known/mercure?match=https%3A%2F%2Fexample.ua%2Frt%2Ft%2F1&authorization='.$jwt,
        '/api/v1/appointments?from=2026-12-07&to=2026-12-08',
    ]);

    expect($uris)->toHaveCount(5)
        ->and($uris[0])->toBe('/api/v1/clients?q=REDACTED')
        ->and($uris[1])->toBe('/api/v1/clients?q=REDACTED')
        ->and($uris[2])->toBe('/api/v1/clients?cursor=REDACTED')
        ->and($uris[3])->toBe('/.well-known/mercure?match=https%3A%2F%2Fexample.ua%2Frt%2Ft%2F1&authorization=REDACTED')
        // Решта параметрів лишається: за ними видно, який період запитував застосунок.
        ->and($uris[4])->toBe('/api/v1/appointments?from=2026-12-07&to=2026-12-08');

    // І ніде більше в журналі процесу.
    expect($output)->toContain('"msg":"handled request"')
        ->not->toContain('0671230001')
        ->not->toContain(rawurlencode('Лєна'))
        ->not->toContain($cursor)
        ->not->toContain($jwt);
});

it('keeps the appointment manage code out of the access log', function () {
    $code = 'Ab3dEf9hIjKl';

    [$uris, $output] = accessLog([
        "/b/{$code}",
        "/b/{$code}.ics",
        "/api/public/v1/b/{$code}",
        "/api/public/v1/b/{$code}/slots?date=2026-12-08",
        "/api/public/v1/b/{$code}/reschedule",
        '/demo/book?s=0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b&src=qr',
    ], ['Referer' => "https://example.ua/b/{$code}"]);

    expect($uris)->toBe([
        '/b/REDACTED',
        '/b/REDACTED.ics',
        '/api/public/v1/b/REDACTED',
        // Що саме запитано (вікна якої дати), лишається для діагностики.
        '/api/public/v1/b/REDACTED/slots?date=2026-12-08',
        '/api/public/v1/b/REDACTED/reschedule',
        // Інші сторінки — без змін.
        '/demo/book?s=0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b&src=qr',
    ]);

    // Ні в URI, ні в Referer, ні деінде в журналі процесу.
    expect($output)->toContain('"msg":"handled request"')
        ->toContain('https://example.ua/b/REDACTED')
        ->not->toContain($code);
});

it('keeps the Telegram webhook secret out of the access log', function () {
    // Задача 2.1.1 (арх. 13.2.1): Telegram шле секрет вебхука заголовком кожного запиту на /webhooks/telegram/{uuid}.
    $secret = 'webhook-secret-0123456789abcdefghijklmnopqrstuvwxyz-ABCDEFGHIJ';

    [$uris, $output] = accessLog(['/webhooks/telegram/0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'], ['X-Telegram-Bot-Api-Secret-Token' => $secret]);

    expect($uris)->toBe(['/webhooks/telegram/0193a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b'])
        ->and($output)->toContain('X-Telegram-Bot-Api-Secret-Token')->toContain('REDACTED')
        ->not->toContain($secret);
});
