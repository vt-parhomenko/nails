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
