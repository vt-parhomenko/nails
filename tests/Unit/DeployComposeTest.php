<?php

/*
 * Інваріанти файлів compose (deploy/), які не видно з тестів застосунку: їх читаємо як текст, бо YAML-парсера
 * в залежностях немає.
 */

/**
 * Текст блоку сервісу (рядки між «  <name>:» і наступним ключем того самого або вищого рівня).
 */
function composeService(string $file, string $service): string
{
    $lines = file(dirname(__DIR__, 2).'/deploy/'.$file, FILE_IGNORE_NEW_LINES) ?: [];
    $block = [];
    $inside = false;

    foreach ($lines as $line) {
        if ($inside && preg_match('/^ {0,2}\S/', $line) === 1) {
            break;
        }

        if ($line === "  {$service}:") {
            $inside = true;

            continue;
        }

        if ($inside) {
            $block[] = $line;
        }
    }

    return $inside ? implode("\n", $block) : throw new RuntimeException("No service {$service} in {$file}.");
}

it('starts PostgreSQL without logging bind parameter values', function (string $file) {
    // Повільні запити й помилки інакше потрапляють у журнал зі значеннями параметрів: ім'я й телефон клієнта
    // (загальний критерій 7 плану, арх. 14.2, 14.5).
    expect(composeService($file, 'postgres'))
        ->toContain('log_parameter_max_length=0')
        ->toContain('log_parameter_max_length_on_error=0');
})->with(['compose.yaml', 'compose.dev.yaml', 'compose.ci.yaml']);

it('builds the frontend in the dev setup when a fresh clone has no Vite manifest', function () {
    // Без public/build/manifest.json сторінка /{slug}/book падає на @vite (resources/views/public/book.blade.php).
    $setup = composeService('compose.dev.yaml', 'setup');

    expect($setup)->toContain('[ -f public/build/manifest.json ] || npm run build')
        // Збірка — після npm ci, до старту app (він чекає на успіх setup).
        ->and(strpos($setup, 'npm run build'))->toBeGreaterThan(strpos($setup, 'npm ci'));
});

it('runs the isolation E2E against a single Octane worker that keeps its connections', function () {
    // Арх. 5.7, п. 7 (задача 1.2.8): один воркер обробляє запити обох тенантів по черзі; без перезапуску посеред тесту.
    $server = composeService('compose.ci.yaml', 'octane');

    expect($server)
        ->toContain('profiles: ["isolation"]')
        ->toContain('--workers=1')
        ->toContain('--max-requests=100000')
        ->and(composeService('compose.ci.yaml', 'isolation'))
        ->toContain('--testsuite=OctaneIsolation')
        ->toContain('OCTANE_ISOLATION_URL: http://octane:8080');
});
