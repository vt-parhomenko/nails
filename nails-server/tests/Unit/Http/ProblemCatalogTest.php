<?php

use App\Platform\Http\ProblemRenderer;
use App\Platform\Http\Problems\ApiProblem;
use Symfony\Component\Finder\Finder;

/*
 * Каталог кодів problem+json (задача 1.2.7, арх. 7.11): коди загальних HTTP-помилок (ProblemRenderer::CODES),
 * коди очікуваних помилок (константи CODE підкласів ApiProblem) і заголовки resources/lang/uk/problems.php
 * мають сходитися. Новий код — підклас ApiProblem з STATUS і CODE, заголовок і рядок у таблиці арх. 7.11.
 */

/**
 * Коди, які ProblemRenderer ставить не за таблицею статусів.
 *
 * @return list<string>
 */
function rendererExtraCodes(): array
{
    return ['validation_failed', 'server_error', 'http_error'];
}

/**
 * @return array<class-string<ApiProblem>, array{status: mixed, code: mixed}>
 */
function apiProblemClasses(): array
{
    $root = dirname(__DIR__, 3);
    $found = [];

    foreach (Finder::create()->files()->name('*.php')->in("{$root}/app") as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], substr($file->getRealPath(), strlen("{$root}/app/")));

        if (! class_exists($class) || ! is_subclass_of($class, ApiProblem::class)) {
            continue;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isAbstract()) {
            $found[$class] = ['status' => $reflection->getConstant('STATUS'), 'code' => $reflection->getConstant('CODE')];
        }
    }

    ksort($found);

    return $found;
}

/**
 * @return array<string, mixed>
 */
function problemTitles(): array
{
    $titles = require dirname(__DIR__, 3).'/resources/lang/uk/problems.php';
    unset($titles['details']);

    return $titles;
}

it('gives every expected problem a final class with an HTTP status and a snake_case code', function () {
    $problems = apiProblemClasses();

    expect($problems)->not->toBeEmpty();

    foreach ($problems as $class => ['status' => $status, 'code' => $code]) {
        expect((new ReflectionClass($class))->isFinal())->toBeTrue("{$class} is not final")
            ->and($status)->toBeInt("{$class}::STATUS")
            ->and($status)->toBeGreaterThanOrEqual(400)->toBeLessThan(600)
            ->and($code)->toBeString("{$class}::CODE")
            ->and($code)->toMatch('/^[a-z][a-z0-9_]*$/');
    }
});

it('keeps codes unique and apart from the generic HTTP codes', function () {
    $codes = array_column(apiProblemClasses(), 'code');

    expect($codes)->toBe(array_values(array_unique($codes)))
        ->and(array_intersect($codes, [...array_values(ProblemRenderer::CODES), ...rendererExtraCodes()]))->toBe([]);
});

it('has a Ukrainian title for every code and no title without a code', function () {
    $codes = [
        ...array_values(ProblemRenderer::CODES),
        ...rendererExtraCodes(),
        ...array_column(apiProblemClasses(), 'code'),
    ];
    $titles = problemTitles();

    expect(array_values(array_diff($codes, array_keys($titles))))->toBe([])
        ->and(array_values(array_diff(array_keys($titles), $codes)))->toBe([]);

    foreach ($titles as $code => $title) {
        expect($title)->toBeString()->not->toBe('', "title of {$code}");
    }
});
