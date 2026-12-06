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

/*
 * E2E ізоляції проти справжнього FrankenPHP (арх. 5.7, п. 7; CI-джоб octane-isolation-e2e): БД уже мігрував сервер і
 * працює з нею паралельно, тож без RefreshTestDatabase — фікстури лише додаються (нові тенанти з випадковими slug).
 */
pest()->extend(TestCase::class)->in('OctaneIsolation');
