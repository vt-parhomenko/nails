<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\DatabaseTruncation;

/**
 * Стан БД між Feature-тестами (арх. 5.7, п. 9): без обгортки в транзакцію, лише очищення через
 * pgsql_migrator. RefreshDatabase і DatabaseTransactions тут не підходять: зовнішня транзакція тесту
 * сховала б витік SET LOCAL між «запитами», а TenantDb::run() у ній вважав би себе вкладеним.
 *
 * - На першому тесті процесу: migrate:fresh під pgsql_migrator разом із тестовими таблицями
 *   з tests/database/migrations (лише в тестових БД).
 * - Далі перед кожним тестом: TRUNCATE непорожніх таблиць під pgsql_migrator (nails_app TRUNCATE не має).
 */
trait RefreshTestDatabase
{
    use DatabaseTruncation;

    /** @var list<string> */
    protected array $connectionsToTruncate = ['pgsql_migrator'];

    protected function beforeTruncatingDatabase(): void
    {
        $this->app->make('migrator')->path(dirname(__DIR__).'/database/migrations');
    }

    /**
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing(): array
    {
        return [
            '--database' => 'pgsql_migrator',
            '--drop-views' => true,
            '--drop-types' => true,
        ];
    }
}
