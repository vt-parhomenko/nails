<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentCatalog;
use App\Modules\Ai\Agent\CanaryGuard;
use App\Modules\Ai\Agent\MasterContext;
use App\Modules\Ai\Agent\PlanDraft;
use App\Modules\Ai\Agent\ToolCallLog;
use App\Modules\Ai\Agent\TurnEvents;
use App\Modules\Ai\Agent\UntrustedText;
use App\Platform\Tenancy\TenantDb;

/**
 * Спільне для інструментів одного ходу (задача 1.5.5): контекст ходу, доступ до БД тенанта, події, журнал викликів,
 * каталог послуг і чернетка плану ходу (задача 1.5.6), текст від клієнток, прочитаний ходом, і canary-токен (задача 1.5.8).
 */
final readonly class ToolKit
{
    public function __construct(
        public MasterContext $ctx,
        public TenantDb $db,
        public TurnEvents $events,
        public ToolCallLog $log,
        public AgentCatalog $catalog,
        public PlanDraft $plan,
        public UntrustedText $untrusted = new UntrustedText,
        public CanaryGuard $canary = new CanaryGuard(''),
    ) {}
}
