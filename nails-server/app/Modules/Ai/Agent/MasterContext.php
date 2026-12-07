<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Data\TenantProfile;
use App\Modules\Tenants\Enums\TenantMode;
use Carbon\CarbonImmutable;

/**
 * Усе, що інструменти й промпт агента майстра знають про хід (задача 1.5.5): хто говорить (учасник — тенант, роль,
 * майстер; арх. 8.0 п. 2: тенант і ідентичність — з контексту, а не з аргументів моделі), тенант і його пояс, «зараз»,
 * сесія й хід, ref сесії, частини доби. Новий на кожен хід.
 */
final readonly class MasterContext
{
    /**
     * @param  array<string, string>  $staffNames  активні майстри тенанта: id → ім'я (у порядку position)
     */
    public function __construct(
        public Member $member,
        public TenantProfile $tenant,
        public CarbonImmutable $now,
        public string $sessionId,
        public string $turnId,
        public ToolRefGuard $refs,
        public RelativeDateResolver $dates,
        public string $afterLunchStartsAt,
        public array $staffNames,
    ) {}

    public function tenantId(): string
    {
        return $this->member->tenantId;
    }

    public function timezone(): string
    {
        return $this->tenant->timezone;
    }

    public function isStudio(): bool
    {
        return $this->tenant->mode === TenantMode::Studio || count($this->staffNames) > 1;
    }

    /** Локальне «зараз» у поясі тенанта. */
    public function localNow(): CarbonImmutable
    {
        return $this->now->setTimezone($this->tenant->timezone);
    }

    public function today(): string
    {
        return $this->localNow()->toDateString();
    }
}
