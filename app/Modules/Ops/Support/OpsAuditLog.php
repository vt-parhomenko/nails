<?php

namespace App\Modules\Ops\Support;

use App\Platform\Tenancy\OpsDb;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Журнал консолі оператора ops_audit_log (арх. 4.1, 14.7). Пише лише nails_ops (pgsql_ops).
 *
 * Рядок вставляється до виконання команди окремим автокомітним запитом, тож лишається в журналі, навіть якщо
 * команда впала чи відкотила свою транзакцію. Після завершення дописуються exit_code і finished_at.
 */
final class OpsAuditLog
{
    public function __construct(
        private readonly OpsDb $db,
        private readonly Config $config,
    ) {}

    /**
     * @param  array<string, mixed>  $args  аргументи й опції з уже замаскованими телефонами
     */
    public function start(string $command, array $args): string
    {
        $connection = $this->db->connection();

        // У відкритій транзакції pgsql_ops запис журналу відкотився б разом із нею.
        if ($connection->transactionLevel() > 0) {
            throw new LogicException('An operator command must not start inside an open transaction of the ops connection.');
        }

        // id — uuidv7() з БД: у межах сесії PostgreSQL він монотонний, тож порядок id — порядок викликів.
        return (string) $connection->table('ops_audit_log')->insertGetId([
            'command' => $command,
            'args' => json_encode($args === [] ? new stdClass : $args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'operator' => $this->operator(),
        ]);
    }

    public function finish(string $id, int $exitCode): void
    {
        $connection = $this->db->connection();

        $connection->table('ops_audit_log')->where('id', $id)->update([
            'finished_at' => $connection->raw('now()'),
            'exit_code' => max(-32768, min(32767, $exitCode)),
        ]);
    }

    /** Хто запустив команду (OPS_OPERATOR або користувач процесу) — і для полів set_by / created_by. */
    public function operator(): string
    {
        $operator = $this->config->get('ops.operator');

        if (! is_string($operator) || trim($operator) === '') {
            $operator = function_exists('posix_geteuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? null) : null;
        }

        return Str::limit(trim((string) ($operator ?: 'unknown')), 64, '');
    }
}
