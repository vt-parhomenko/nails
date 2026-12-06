<?php

namespace App\Platform\Tenancy;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;

/**
 * Міжтенантний доступ до БД для консолі оператора (арх. 5.5): з'єднання pgsql_ops під роллю nails_ops
 * (BYPASSRLS, DML без DDL).
 *
 * RLS тут не діє, тож користуватися класом можуть лише команди з переліку арх. 5.5 (tenant:create,
 * catalog:seed …) і журнал ops_audit_log — перелік закріплено arch-тестом tests/Arch/OpsConnectionTest.php.
 * Тенантні команди працюють під nails_app через TenantDb::run().
 */
final class OpsDb
{
    public const string CONNECTION = 'pgsql_ops';

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * Коротка транзакція на pgsql_ops. Вкладати її в іншу транзакцію цього з'єднання не можна:
     * кожна операція оператора має комітитися сама.
     *
     * @template TResult
     *
     * @param  Closure(Connection): TResult  $fn
     * @return TResult
     */
    public function run(Closure $fn): mixed
    {
        $connection = $this->connection();

        if ($connection->transactionLevel() > 0) {
            throw new LogicException('OpsDb::run() must open the outermost transaction of its connection.');
        }

        return $connection->transaction(fn (): mixed => $fn($connection));
    }

    /**
     * З'єднання без транзакції: окремі автокомітні запити (журнал ops_audit_log).
     */
    public function connection(): Connection
    {
        return $this->db->connection(self::CONNECTION);
    }
}
