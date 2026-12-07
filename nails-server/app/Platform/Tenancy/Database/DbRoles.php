<?php

namespace App\Platform\Tenancy\Database;

/**
 * Ролі PostgreSQL (арх. 5.1). Створює docker/postgres/initdb/01-roles.sql; тут — лише імена для міграцій.
 */
final class DbRoles
{
    /** Власник схеми, DDL, BYPASSRLS. */
    public const string MIGRATOR = 'nails_migrator';

    /** Рантайм застосунку: DML під RLS. */
    public const string APP = 'nails_app';

    /** Міжтенантні операції консолі: DML без DDL, BYPASSRLS. */
    public const string OPS = 'nails_ops';
}
