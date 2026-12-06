<?php

use Tests\Support\RefreshTestDatabase;
use Tests\TestCase;

/*
 * Feature-тести працюють на справжньому PostgreSQL 19 і Redis під роллю nails_app (арх. 5.7, 14.6).
 * Стан БД — RefreshTestDatabase: міграції й очищення через pgsql_migrator, без обгортки в транзакцію (арх. 5.7, п. 9).
 * Unit-тести БД не чіпають.
 */
pest()->extend(TestCase::class)->use(RefreshTestDatabase::class)->in('Feature');
pest()->extend(TestCase::class)->in('Unit');
