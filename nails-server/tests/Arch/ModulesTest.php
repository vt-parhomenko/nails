<?php

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;

/*
 * Межі модулів (арх. 3.2, правило 2): модуль не звертається до моделей іншого модуля напряму —
 * лише через Contracts, Actions і доменні події. Перелічення (Enums) іншого модуля можна використовувати.
 *
 * Доповнення задачі 1.2.7: з чужого модуля можна брати лише Contracts, Actions, Events, а також типи, які вони
 * приймають, повертають чи кидають (Data, Enums, Exceptions); контракти — інтерфейси; Actions — final-класи
 * з handle() без HTTP-шару; доменні події — незмінні, після коміту й без моделей; queued listeners заборонені.
 */

$modulesRoot = dirname(__DIR__, 2).'/app/Modules';

$modules = array_map(
    fn ($dir) => $dir->getFilename(),
    iterator_to_array(Finder::create()->directories()->depth(0)->in($modulesRoot), false),
);
sort($modules);

foreach ($modules as $module) {
    $foreignModels = array_values(array_map(
        fn (string $other) => "App\\Modules\\{$other}\\Models",
        array_filter($modules, fn (string $other) => $other !== $module),
    ));

    arch("module {$module} does not use models of other modules")
        ->expect("App\\Modules\\{$module}")
        ->not->toUse($foreignModels);
}

/** Частини чужого модуля, доступні іншим модулям (арх. 3.2, правило 2). */
$publicParts = ['Contracts', 'Actions', 'Events', 'Data', 'Enums', 'Exceptions'];

/**
 * Свідомі винятки: клас чужого модуля поза \$publicParts => модулі, яким його можна брати.
 * TenantSlug — правило формату slug, звірене з CHECK у БД (арх. 4.12); консоль перевіряє ним аргумент до запису.
 */
$referenceExceptions = [
    'App\Modules\Tenants\Support\TenantSlug' => ['Ops'],
];

/**
 * Класи модулів, на які посилається PHP-файл: імпорти й повні імена в коді (коментарі не рахуються).
 *
 * @return list<string>
 */
function moduleClassReferences(string $file): array
{
    $found = [];

    foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
        if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
            $name = ltrim($token->text, '\\');

            if (str_starts_with($name, 'App\Modules\\')) {
                $found[] = $name;
            }
        }
    }

    return array_values(array_unique($found));
}

/**
 * Класи модулів, оголошені у файлах app/Modules/<модуль>/<частина>.
 *
 * @return list<class-string>
 */
function moduleClassesIn(string $part): array
{
    $root = dirname(__DIR__, 2);
    $classes = [];

    foreach (glob("{$root}/app/Modules/*/{$part}", GLOB_ONLYDIR) ?: [] as $dir) {
        foreach (Finder::create()->files()->name('*.php')->in($dir) as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getRealPath(), strlen("{$root}/app/")));

            if (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class)) {
                $classes[] = $class;
            }
        }
    }

    sort($classes);

    return $classes;
}

it('lets a module reach into another module only through its public parts', function () use ($modules, $modulesRoot, $publicParts, $referenceExceptions) {
    $offenders = [];

    foreach ($modules as $module) {
        foreach (Finder::create()->files()->name('*.php')->in("{$modulesRoot}/{$module}") as $file) {
            foreach (moduleClassReferences($file->getRealPath()) as $reference) {
                $parts = explode('\\', $reference);
                [$owner, $part] = [$parts[2] ?? '', $parts[3] ?? ''];

                $allowed = $owner === $module
                    || in_array($part, $publicParts, true)
                    || in_array($module, $referenceExceptions[$reference] ?? [], true);

                if (! $allowed) {
                    $offenders[] = "{$module}/{$file->getRelativePathname()} → {$reference}";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('checks module references for real', function () use ($modulesRoot) {
    // Контроль: у Booking справді є посилання на чужі Contracts, тож перевірка вище не холоста.
    $references = moduleClassReferences("{$modulesRoot}/Booking/Actions/CreatePublicBooking.php");

    expect($references)->toContain('App\Modules\Tenants\Contracts\TenantDirectory');
});

it('declares module contracts as interfaces', function () {
    $classes = moduleClassesIn('Contracts');

    expect($classes)->not->toBe([])
        ->and(array_values(array_filter($classes, fn (string $class) => ! interface_exists($class))))->toBe([]);
});

it('keeps actions final, with handle(), and free of the HTTP layer', function () {
    $offenders = [];

    foreach (moduleClassesIn('Actions') as $class) {
        $reflection = new ReflectionClass($class);

        if (! $reflection->isFinal() || ! $reflection->hasMethod('handle') || ! $reflection->getMethod('handle')->isPublic()) {
            $offenders[] = "{$class}: final class with public handle()";
        }

        foreach (moduleClassReferences((string) $reflection->getFileName()) as $reference) {
            if (preg_match('/^App\\\\Modules\\\\[^\\\\]+\\\\Http\\\\/', $reference) === 1) {
                $offenders[] = "{$class} → {$reference}";
            }
        }

        $source = (string) file_get_contents((string) $reflection->getFileName());

        foreach (['Illuminate\Http\\', 'App\Platform\Http\\'] as $http) {
            if (str_contains($source, "use {$http}")) {
                $offenders[] = "{$class} → {$http}";
            }
        }
    }

    expect(moduleClassesIn('Actions'))->not->toBe([])
        ->and($offenders)->toBe([]);
});

it('keeps domain events immutable, dispatched after commit and free of models', function () {
    $offenders = [];

    foreach (moduleClassesIn('Events') as $class) {
        $reflection = new ReflectionClass($class);

        if (! $reflection->isFinal() || ! $reflection->isReadOnly()) {
            $offenders[] = "{$class}: final readonly";
        }

        // Слухачі не мають бачити незакомічених чи відкочених змін (транзакція на запит, арх. 5.4).
        if (! $reflection->implementsInterface(ShouldDispatchAfterCommit::class)) {
            $offenders[] = "{$class}: ShouldDispatchAfterCommit";
        }

        // Лише id і DTO: модель у черзі перечитувалася б поза контекстом тенанта.
        foreach ($reflection->getProperties() as $property) {
            $type = $property->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_a($type->getName(), Model::class, true)) {
                $offenders[] = "{$class}::\${$property->getName()} is a model";
            }
        }

        foreach (moduleClassReferences((string) $reflection->getFileName()) as $reference) {
            if (str_contains($reference, '\Models\\')) {
                $offenders[] = "{$class} → {$reference}";
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('handles domain events in synchronous listeners only', function () {
    // RunAsTenant не бачить тенанта в CallQueuedListener (арх. 5.4), тож роботу в черзі робить задача
    // (TenantJob або #[SystemJob]), яку диспетчеризує синхронний слухач.
    $queued = array_values(array_filter(
        moduleClassesIn('Listeners'),
        fn (string $class) => (new ReflectionClass($class))->implementsInterface(ShouldQueue::class),
    ));

    expect($queued)->toBe([]);
});
