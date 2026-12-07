<?php

namespace Tests\Support;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Окрема БД для кожного процесу pest --parallel.
 *
 * Вбудований механізм Laravel (nails_test_test_N) не підходить: він створює БД з'єднанням за замовчуванням
 * (nails_app без CREATEDB) і перемикає лише його, а pgsql_migrator і pgsql_audit лишаються на nails_test.
 * Тому він вимкнений (LARAVEL_PARALLEL_TESTING_WITHOUT_DATABASES у phpunit.xml), а натомість:
 * - процес із TEST_TOKEN=N один раз пересоздає nails_test_N з порожнього шаблону nails_test_template
 *   (власник nails_migrator і права — як у робочої БД, deploy/test/postgres-initdb/10-test-dbs.sql);
 *   створює суперкористувач dev/CI-кластера (DB_TEST_ADMIN_USERNAME/PASSWORD), бо ролі застосунку,
 *   як і на сервері, не мають CREATEDB;
 * - DB_DATABASE підміняється в оточенні процесу ще до створення застосунку, тож усі з'єднання
 *   (і застосунки, які тест створює сам, як воркер Octane) працюють з однією БД;
 * - схему створює RefreshTestDatabase (migrate:fresh під pgsql_migrator на першому тесті процесу).
 * Без --parallel тести працюють з nails_test.
 */
final class TestDatabase
{
    private const string TEMPLATE = 'nails_test_template';

    private static bool $prepared = false;

    public static function prepareProcess(): void
    {
        if (self::$prepared) {
            return;
        }

        self::$prepared = true;

        $token = self::env('TEST_TOKEN');

        if ($token === null) {
            return;
        }

        $base = self::env('DB_DATABASE');

        if ($base !== 'nails_test' || preg_match('/^\d+$/D', $token) !== 1) {
            throw new RuntimeException('Parallel test databases are derived only from nails_test.');
        }

        $database = "{$base}_{$token}";

        self::recreate($database);
        self::setEnv('DB_DATABASE', $database);
    }

    private static function recreate(string $database): void
    {
        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=postgres', self::env('DB_HOST') ?? '127.0.0.1', self::env('DB_PORT') ?? '5432');
        $admin = new PDO($dsn, self::env('DB_TEST_ADMIN_USERNAME') ?? 'nails', self::env('DB_TEST_ADMIN_PASSWORD') ?? 'nails', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        $admin->exec(sprintf('drop database if exists "%s" with (force)', $database));

        // Кілька процесів копіюють той самий шаблон одночасно; на випадок конфлікту — короткі повтори.
        for ($attempt = 1; ; $attempt++) {
            try {
                $admin->exec(sprintf('create database "%s" owner nails_migrator template %s', $database, self::TEMPLATE));

                return;
            } catch (PDOException $e) {
                if ($attempt >= 5) {
                    throw $e;
                }

                usleep(200_000 * $attempt);
            }
        }
    }

    private static function env(string $name): ?string
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function setEnv(string $name, string $value): void
    {
        $_SERVER[$name] = $value;
        $_ENV[$name] = $value;
        putenv("{$name}={$value}");
    }
}
