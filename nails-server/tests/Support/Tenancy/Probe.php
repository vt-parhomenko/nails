<?php

namespace Tests\Support\Tenancy;

use App\Platform\Tenancy\Listeners\ResetDbOnLifecycle;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Дані й спостереження для тестів ізоляції на тестових таблицях rls_probe_*.
 * Фікстури пишуться через pgsql_migrator (BYPASSRLS), а перевірки йдуть під nails_app.
 */
final class Probe
{
    public static function tenant(): string
    {
        return (string) Str::uuid();
    }

    /**
     * @return list<string> id створених нотаток
     */
    public static function seedNotes(string $tenantId, int $count = 2): array
    {
        $ids = [];

        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $id = (string) Str::uuid();

            self::migrator()->table('rls_probe_notes')->insert([
                'id' => $id,
                'tenant_id' => $tenantId,
                'body' => "note {$i} of {$tenantId}",
            ]);
        }

        return $ids;
    }

    /**
     * Скільки рядків таблиці бачить роль з повним обходом RLS (для перевірки, що запис справді є чи його немає).
     */
    public static function countAll(string $table, ?string $tenantId = null): int
    {
        $query = self::migrator()->table($table);

        if ($tenantId !== null) {
            $query->where('tenant_id', $tenantId);
        }

        return $query->count();
    }

    /**
     * Стан сесії з'єднання: тенант, рівень транзакції Laravel, транзакція на сервері, PID бекенда.
     *
     * @return array{tenant: string, level: int, server_tx: bool, pid: int}
     */
    public static function session(string $connection = 'pgsql'): array
    {
        $db = DB::connection($connection);
        $row = $db->selectOne("select coalesce(current_setting('app.tenant_id', true), '') as tenant, pg_backend_pid() as pid");

        return [
            'tenant' => $row->tenant,
            'level' => $db->transactionLevel(),
            // pdo_pgsql бере стан транзакції із самого з'єднання (PQtransactionStatus), а не з лічильника Laravel.
            'server_tx' => $db->getPdo()->inTransaction(),
            'pid' => (int) $row->pid,
        ];
    }

    /**
     * Що бачить поточний код: TenantContext, стан сесії pgsql і видимі під nails_app нотатки.
     *
     * @return array{context: ?string, actor: ?string, session: array{tenant: string, level: int, server_tx: bool, pid: int}, notes: list<string>}
     */
    public static function snapshot(): array
    {
        $context = app(TenantContext::class);

        return [
            'context' => $context->tenantId(),
            'actor' => $context->actor()?->id,
            'session' => self::session(),
            'notes' => DB::connection('pgsql')->table('rls_probe_notes')->orderBy('id')->pluck('id')->all(),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * Для контрольних тестів: прибирає запобіжник ResetDbOnLifecycle з указаних подій, решту слухачів лишає.
     *
     * @param  list<class-string>  $events
     */
    public static function removeLifecycleGuard(Dispatcher $dispatcher, array $events): void
    {
        $raw = $dispatcher->getRawListeners();

        foreach ($events as $event) {
            $dispatcher->forget($event);

            foreach ($raw[$event] ?? [] as $listener) {
                if ($listener !== ResetDbOnLifecycle::class) {
                    $dispatcher->listen($event, $listener);
                }
            }
        }
    }

    public static function migrator(): Connection
    {
        return DB::connection('pgsql_migrator');
    }
}
