<?php

namespace App\Modules\Identity\Data;

use App\Modules\Identity\Enums\MembershipRole;

/**
 * Учасник тенанта, від імені якого йде запит API майстра (членство з TenantContext).
 *
 * Видимість у студії (арх. 5.6, задача 1.2.9): власник бачить і змінює дані всіх майстрів, майстер — лише свої
 * (staffId). Тут — базові правила; що саме дозволено з кожним ресурсом, вирішують Policies модулів
 * (`<Модуль>\Policies`), а списки обмежують скоупи VisibleToActor (записи, клієнти).
 */
final readonly class Member
{
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $userId,
        public MembershipRole $role,
        public string $staffId,
    ) {}

    public function isOwner(): bool
    {
        return $this->role === MembershipRole::Owner;
    }

    /** Дані цього майстра (записи, розклад, вікна, послуги майстра) учаснику видно: власнику — будь-якого, майстру — свої. */
    public function canSeeStaff(string $staffId): bool
    {
        return $this->isOwner() || $staffId === $this->staffId;
    }

    /** Чиї дані бачить учасник: null — усіх майстрів тенанта (власник), інакше — лише цього майстра. */
    public function staffScope(): ?string
    {
        return $this->isOwner() ? null : $this->staffId;
    }

    /**
     * Майстер, для якого діє учасник, коли майстра названо вільно (`master_ref` агента, арх. 5.6, 8.5.3): власник —
     * названий або сам, решта — завжди сам, хоч би кого назвали.
     */
    public function staffFor(?string $requestedStaffId): string
    {
        return $this->isOwner() && $requestedStaffId !== null ? $requestedStaffId : $this->staffId;
    }
}
