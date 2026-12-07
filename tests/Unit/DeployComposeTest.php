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

it('checkpoints the ephemeral CI database often enough for pest --parallel on a small tmpfs', function () {
    // TRUNCATE лишає старі файли таблиць до контрольної точки: без частих контрольних точок 8 процесів вичерпували inode-и
    // tmpfs Docker Desktop (VM 4 ГБ) — сотні хибних «No space left on device» (приймання віхи 1.5).
    expect(composeService('compose.ci.yaml', 'postgres'))
        ->toContain('/var/lib/postgresql')
        ->toContain('checkpoint_timeout=30s')
        ->toContain('max_wal_size=64MB');
});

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

it('prepares the demo account in the dev setup after the migrations', function () {
    // ТЗ «Тестовий акаунт для локальної розробки» (арх. 14.7): демо-тенант з'являється сам під час підняття dev-стека.
    $setup = composeService('compose.dev.yaml', 'setup');

    expect($setup)->toContain('php artisan demo:seed --owner-phone="$$LOCAL_LOGIN_PHONE" --appointments')
        ->and(strrpos($setup, 'demo:seed'))->toBeGreaterThan(strrpos($setup, 'migrate --force'));
});

it('sets the permanent demo login code only in the dev environment file', function () {
    $env = fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 2).'/deploy/env/'.$file);

    expect($env('dev.env'))
        ->toContain("APP_ENV=local\n")
        ->toContain("LOCAL_LOGIN_PHONE=+380501234567\n")
        ->toContain("LOCAL_LOGIN_CODE=000000\n");

    // Зразки env-файлів сервера (production, staging) — без постійного коду; діяти він там однаково не може.
    foreach (['app.env.example', 'ops.env.example', 'migrator.env.example', 'postgres.env.example'] as $file) {
        expect($env($file))->not->toContain('LOCAL_LOGIN_');
    }
});

it('checks the AI model chains on the live catalog when the scheduler starts', function () {
    // Арх. 8.2, задача 1.5.2: «на старті застосунку й після щоденної синхронізації» — алерт власнику, планувальник іде далі.
    $scheduler = composeService('compose.yaml', 'scheduler');

    expect($scheduler)->toContain('php artisan openrouter:sync-models; php artisan ai:check-model-params --alert; exec php artisan schedule:work');
});

it('loads the OpenRouter catalog snapshot into an empty dev database after the migrations', function () {
    // Заглушка AI в dev без ключа рахує кредити за цінами знімка (задача 1.5.2).
    $setup = composeService('compose.dev.yaml', 'setup');

    expect($setup)->toContain('php artisan ai:catalog-snapshot --load')
        ->and(strpos($setup, 'ai:catalog-snapshot'))->toBeGreaterThan(strrpos($setup, 'migrate --force'));
});

it('runs the AI stub only in the dev environment file', function () {
    $dev = (string) file_get_contents(dirname(__DIR__, 2).'/deploy/env/dev.env');
    $app = (string) file_get_contents(dirname(__DIR__, 2).'/deploy/env/app.env.example');

    expect($dev)->toContain('AI_DRIVER=stub')
        ->and($app)->toContain('AI_DRIVER=openrouter')
        ->and($app)->not->toContain('AI_DRIVER=stub')
        ->and($app)->not->toContain('OPENROUTER_BENCH_API_KEY');
});
