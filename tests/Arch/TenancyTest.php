<?php

use App\Platform\Tenancy\Jobs\SystemJob;
use App\Platform\Tenancy\Jobs\TenantJob;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Queue\ShouldQueue;
use Symfony\Component\Finder\Finder;

/*
 * Архітектурні правила тенантності (арх. 3.2, правила 3–6; арх. 5.4).
 */

/**
 * @return list<string> шляхи PHP-файлів відносно кореня репозиторію
 */
function phpFilesIn(string ...$directories): array
{
    $root = dirname(__DIR__, 2);
    $files = [];

    foreach (Finder::create()->files()->name('*.php')->in(array_map(fn (string $d) => "{$root}/{$d}", $directories)) as $file) {
        $files[] = substr($file->getRealPath(), strlen($root) + 1);
    }

    sort($files);

    return $files;
}

/**
 * @return list<class-string>
 */
function appClasses(): array
{
    $classes = [];

    foreach (phpFilesIn('app') as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file, strlen('app/')));

        if (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class)) {
            $classes[] = $class;
        }
    }

    return $classes;
}

arch('Platform does not depend on business modules')
    ->expect('App\Platform')
    ->not->toUse('App\Modules');

/**
 * Місця, де код змінює стан сесії PostgreSQL: рядкові літерали (коментарі не рахуються) із set_config
 * і SQL, що починається з SET/RESET (SET LOCAL, SET ROLE, SET app.…, RESET ALL).
 *
 * @param  list<string>  $files
 * @return list<string>
 */
function sessionStateStatements(array $files): array
{
    $found = [];

    foreach ($files as $file) {
        foreach (PhpToken::tokenize((string) file_get_contents(dirname(__DIR__, 2).'/'.$file)) as $token) {
            if (! $token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
                continue;
            }

            $sql = ltrim(trim($token->text, '\'"'));

            if (stripos($sql, 'set_config') !== false || preg_match('/^(SET|RESET)\s/i', $sql) === 1) {
                $found[] = "{$file}:{$token->line}";
            }
        }
    }

    return $found;
}

it('sets PostgreSQL session state only in Platform\Tenancy', function () {
    $files = phpFilesIn('app', 'config', 'database', 'routes');
    [$tenancy, $rest] = collect($files)->partition(fn (string $f) => str_starts_with($f, 'app/Platform/Tenancy/'));

    expect(sessionStateStatements($rest->values()->all()))->toBe([])
        // Перевірка не холоста: у самому Platform\Tenancy вона знаходить TenantDb і запобіжник.
        ->and(sessionStateStatements($tenancy->values()->all()))->not->toBe([]);
});

it('keeps no mutable static state in application classes', function () {
    $offenders = [];

    foreach (appClasses() as $class) {
        $reflection = new ReflectionClass($class);

        foreach ($reflection->getProperties(ReflectionProperty::IS_STATIC) as $property) {
            if (str_starts_with($property->getDeclaringClass()->getName(), 'App\\')) {
                $offenders[] = "{$class}::\${$property->getName()}";
            }
        }

        foreach ($reflection->getMethods() as $method) {
            if ($method->getDeclaringClass()->getName() === $class && $method->getStaticVariables() !== []) {
                $offenders[] = "{$class}::{$method->getName()}() static variables";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('marks every queued job as a TenantJob or a #[SystemJob]', function () {
    $offenders = [];

    foreach (appClasses() as $class) {
        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable() || ! $reflection->implementsInterface(ShouldQueue::class)) {
            continue;
        }

        $isTenant = $reflection->implementsInterface(TenantJob::class);
        $isSystem = $reflection->getAttributes(SystemJob::class) !== [];

        if ($isTenant === $isSystem) {
            $offenders[] = $class;
        }
    }

    expect($offenders)->toBe([]);
});

it('registers tenant-dependent services only as scoped', function () {
    expect((new ReflectionClass(TenantContext::class))->getAttributes(Scoped::class))->toHaveCount(1)
        ->and((new ReflectionClass(TenantDb::class))->getAttributes(Scoped::class))->toHaveCount(1);

    $offenders = [];

    foreach (appClasses() as $class) {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null || $reflection->getAttributes(Scoped::class) !== []) {
            continue;
        }

        $dependsOnTenant = collect($constructor->getParameters())
            ->contains(fn (ReflectionParameter $p) => in_array((string) $p->getType(), [TenantContext::class, TenantDb::class], true));

        if ($dependsOnTenant && $reflection->getAttributes(Singleton::class) !== []) {
            $offenders[] = $class;
        }
    }

    expect($offenders)->toBe([]);
});
