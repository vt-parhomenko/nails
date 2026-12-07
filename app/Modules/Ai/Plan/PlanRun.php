<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Booking\Data\AppointmentActor;
use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Data\TenantProfile;
use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;

/**
 * Один прогін плану (задача 1.5.6): пробний (dryRun — усе в точці збереження, яку відкочують) чи справжній після
 * підтвердження. Учасник — той, хто говорить з агентом: від його імені діють Actions (актор master_agent, майстер і
 * користувач учасника, арх. 7.19), його видимість обмежує дані (5.6).
 */
final readonly class PlanRun
{
    public function __construct(
        public Connection $db,
        public Member $member,
        public TenantProfile $tenant,
        public CarbonImmutable $now,
        public bool $dryRun,
    ) {}

    public function tenantId(): string
    {
        return $this->member->tenantId;
    }

    public function timezone(): string
    {
        return $this->tenant->timezone;
    }

    /** Актор журналів для змін агента: master_agent, майстер і користувач учасника (арх. 7.19). */
    public function actor(): AppointmentActor
    {
        return new AppointmentActor(ActorKind::MasterAgent, $this->member->staffId, $this->member->userId);
    }

    public function today(): string
    {
        return $this->now->setTimezone($this->tenant->timezone)->toDateString();
    }

    /** Локальна дата моменту в поясі тенанта. */
    public function localDate(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->tenant->timezone)->toDateString();
    }

    /** Локальний час моменту 'HH:MM'. */
    public function clock(CarbonImmutable $moment): string
    {
        return $moment->setTimezone($this->tenant->timezone)->format('H:i');
    }
}
