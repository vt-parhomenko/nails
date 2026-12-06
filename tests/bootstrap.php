<?php

/*
 * PHPUnit пише змінні <env> з phpunit.xml лише в $_ENV і putenv(), а Laravel читає оточення спершу
 * з $_SERVER, де вже лежить оточення контейнера (у dev — deploy/env/dev.env з DB_DATABASE=nails).
 * Без цього кроку тести в dev-контейнері працювали б з робочою БД nails і з Redis-чергою.
 * $_ENV тут містить лише те, що виставив PHPUnit (variables_order без E), тож переносимо його цілком.
 */

require __DIR__.'/../vendor/autoload.php';

foreach ($_ENV as $name => $value) {
    if (is_string($value)) {
        $_SERVER[$name] = $value;
    }
}
