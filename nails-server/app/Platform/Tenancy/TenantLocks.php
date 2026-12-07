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
 * - Зміна slug (1.3.1) — глобальні ексклюзивні «slug:{slug}» на старий і новий — slugsExclusive().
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

    /**
     * Підтвердження плану агента (PlanExecutor, арх. 6.5, 8.5.4; задача 1.5.6): усі lock-и зачеплених майстрів і дат —
     * одразу, до повторної перевірки пунктів, у тому самому порядку, що forBooking: спільний key(tenant, 'rules') → для
     * кожного майстра за staff_id key(tenant, staff, 'schedule') — ексклюзивний, якщо план змінює його розклад (вихідний,
     * виняток, шаблон), інакше спільний → ексклюзивні key(tenant, staff, date) за зростанням дат. Тож клієнтський запис і
     * «вихідний» плану на ту саму дату серіалізуються, а підвищення спільного lock розкладу до ексклюзивного посеред
     * транзакції (дедлок із записом, що вже тримає спільний) не потрібне.
     *
     * @param  array<string, list<string>>  $datesByStaff  майстер → локальні дати Y-m-d
     * @param  list<string>  $scheduleStaffIds  майстри, чий розклад змінює план
     */
    public function forPlan(Connection $db, array $datesByStaff, array $scheduleStaffIds): void
    {
        $this->assertInTransaction($db);

        foreach ($scheduleStaffIds as $staffId) {
            $datesByStaff[$staffId] ??= [];
        }

        ksort($datesByStaff, SORT_STRING);
        $this->lock($db, $this->key(null, 'rules'), shared: true);

        foreach ($datesByStaff as $staffId => $dates) {
            $this->lock($db, $this->key((string) $staffId, 'schedule'), shared: ! in_array($staffId, $scheduleStaffIds, true));
            $dates = array_values(array_unique($dates));
            sort($dates, SORT_STRING);

            foreach ($dates as $date) {
                $this->lock($db, $this->key((string) $staffId, $date), shared: false);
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
     * Зміна slug (задача 1.3.1): ексклюзивні lock-и на старий і новий slug за зростанням — спільні для всіх тенантів
     * (ключ без тенанта: «slug:{slug}»), тож два тенанти не займуть той самий slug і slug не стане водночас чиїмось
     * поточним і чужим старим. Інших lock-ів зміна slug не бере, тож порядок із ними не перетинається.
     *
     * @param  list<string>  $slugs
     */
    public function slugsExclusive(Connection $db, array $slugs): void
    {
        $this->assertInTransaction($db);
        $slugs = array_values(array_unique($slugs));
        sort($slugs, SORT_STRING);

        foreach ($slugs as $slug) {
            $this->lock($db, 'slug:'.$slug, shared: false);
        }
    }

    /**
     * Нова команда агента майстра (POST /agent/turns, задача 1.5.5): ексклюзивний lock користувача в тенанті, тож
     * повтор із тим самим client_turn_id і скасування попереднього активного ходу не перетинаються з паралельним
     * запитом того самого користувача (один активний хід, арх. 8.5.1). Інших lock-ів ця транзакція не бере.
     */
    public function agentTurns(Connection $db, string $userId): void
    {
        $this->assertInTransaction($db);
        $this->lock($db, $this->key(null, 'agent:'.$userId), shared: false);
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
