<?php

namespace App\Platform\Tenancy;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Database\Connection;
use LogicException;

/**
 * Advisory-lock тенанта (арх. 6.5): узгоджують запис на слот із повторною перевіркою доступності та зі змінами
 * розкладу й правил. Лише транзакційні (pg_advisory_xact_lock*): відпускаються самі на коміті чи відкаті.
 *
 *   key(tenant, staff?, part) = hashtextextended(tenant_id || ':' || coalesce(staff_id, '') || ':' || part, 0)
 *
 * - Запис і перенесення (forBooking): спільний key(tenant, 'rules') → для кожного майстра за staff_id спільний
 *   key(tenant, staff, 'schedule') → для кожної дати за зростанням ексклюзивний key(tenant, staff, date).
 *   Порядок однаковий для всіх транзакцій, тож дедлоків між ними немає. Усі lock — до перевірок і SAVEPOINT.
 * - Мутації розкладу (1.2.2) беруть ексклюзивний key(tenant, staff, 'schedule') — scheduleExclusive();
 *   зміни правил і періодів (1.2.3) — ексклюзивний key(tenant, 'rules') — rulesExclusive().
 *
 * Тенант — з TenantContext; викликати лише в транзакції тенанта (TenantDb, middleware tenant.*).
 */
#[Scoped]
final readonly class TenantLocks
{
    public function __construct(private TenantContext $context) {}

    /**
     * @param  list<string>  $staffIds  кандидати (у студії «будь-який» — усі)
     * @param  list<string>  $dates  локальні дати тенанта Y-m-d (перенесення — стара й нова)
     */
    public function forBooking(Connection $db, array $staffIds, array $dates): void
    {
        $this->assertInTransaction($db);

        $staffIds = array_values(array_unique($staffIds));
        $dates = array_values(array_unique($dates));
        sort($staffIds, SORT_STRING);
        sort($dates, SORT_STRING);

        $this->lock($db, $this->key(null, 'rules'), shared: true);

        foreach ($staffIds as $staffId) {
            $this->lock($db, $this->key($staffId, 'schedule'), shared: true);

            foreach ($dates as $date) {
                $this->lock($db, $this->key($staffId, $date), shared: false);
            }
        }
    }

    /** Будь-яка мутація розкладу майстра: тижневий шаблон, винятки всіх режимів (арх. 6.5; задача 1.2.2). */
    public function scheduleExclusive(Connection $db, string $staffId): void
    {
        $this->assertInTransaction($db);
        $this->lock($db, $this->key($staffId, 'schedule'), shared: false);
    }

    /** Будь-яка зміна правил запису: дефолтний рядок і періоди (арх. 6.5; задача 1.2.3). */
    public function rulesExclusive(Connection $db): void
    {
        $this->assertInTransaction($db);
        $this->lock($db, $this->key(null, 'rules'), shared: false);
    }

    /**
     * Текст ключа до хешування (hashtextextended рахує PostgreSQL): tenant:staff:part.
     */
    public function key(?string $staffId, string $part): string
    {
        return $this->context->requireTenantId().':'.($staffId ?? '').':'.$part;
    }

    private function lock(Connection $db, string $key, bool $shared): void
    {
        $function = $shared ? 'pg_advisory_xact_lock_shared' : 'pg_advisory_xact_lock';

        $db->select("select {$function}(hashtextextended(?, 0))", [$key]);
    }

    private function assertInTransaction(Connection $db): void
    {
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Tenant advisory locks are taken only inside a tenant transaction.');
        }
    }
}
