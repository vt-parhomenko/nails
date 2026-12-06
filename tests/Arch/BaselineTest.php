<?php

/*
 * Базові архітектурні правила (арх. 3.2). Правила модулів і тенантності додає задача 1.1.2.
 */

arch('no debugging leftovers')
    ->preset()
    ->php();

arch('no insecure functions')
    ->preset()
    ->security();

arch('env() is used only in config/')
    ->expect(['App', 'Database'])
    ->not->toUse('env');
