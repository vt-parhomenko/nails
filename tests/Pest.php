<?php

use Tests\TestCase;

/*
 * Feature-тести працюють на справжньому PostgreSQL 19 і Redis (арх. 5.7, 14.6).
 * Тести ізоляції тенантів не загортаємо в транзакцію: лише DatabaseTruncation (арх. 5.7, п. 9).
 */
pest()->extend(TestCase::class)->in('Feature', 'Unit');
