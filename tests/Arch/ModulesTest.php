<?php

use Symfony\Component\Finder\Finder;

/*
 * Межі модулів (арх. 3.2, правило 2): модуль не звертається до моделей іншого модуля напряму —
 * лише через Contracts, Actions і доменні події. Перелічення (Enums) іншого модуля можна використовувати.
 */

$modules = array_map(
    fn ($dir) => $dir->getFilename(),
    iterator_to_array(Finder::create()->directories()->depth(0)->in(dirname(__DIR__, 2).'/app/Modules'), false),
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
