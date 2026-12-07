<?php

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Data\Member;

/**
 * Учасники тенанта для інших модулів (арх. 3.2, правило 2): хто діє в поточному запиті API майстра (членство, яке
 * middleware tenant.token або tenant.manual поклало в TenantContext, з роллю й записом staff) і кому адресувати
 * сповіщення про тенант (з 1.5.1).
 */
interface MemberDirectory
{
    /**
     * Учасник поточного запиту або null, якщо актор — не членство (система, клієнт) чи контексту немає.
     */
    public function current(): ?Member;

    /**
     * Учасник за користувачем, якщо його членство в тенанті досі дає доступ (як ActiveMembershipResolver: членство
     * active, користувач не вимкнений, майстер активний, тенант не призупинений), інакше null. Для задач черги, що діють
     * від імені користувача (хід агента майстра RunMasterTurn, задача 1.5.5): права перевіряються на момент виконання.
     * Викликається в транзакції тенанта (RLS).
     */
    public function active(string $tenantId, string $userId): ?Member;

    /**
     * Користувачі — активні власниці тенанта (членство owner зі статусом active, користувач не вимкнений): адресати
     * сповіщень про тенант загалом (кредити, звіт про витрати, арх. 9.3, 9.5). Соло-майстер і є власницею.
     *
     * @return list<string>
     */
    public function activeOwnerUserIds(string $tenantId): array;
}
