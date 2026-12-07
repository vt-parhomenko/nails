<?php

namespace App\Modules\Ai\Agent\Tools;

use App\Modules\Ai\Agent\AgentCatalog;
use App\Modules\Ai\Agent\MasterContext;
use App\Modules\Ai\Agent\ToolCallLog;
use App\Modules\Ai\Agent\TurnEvents;
use App\Platform\Tenancy\TenantDb;

/**
 * Спільне для інструментів одного ходу (задача 1.5.5): контекст ходу, доступ до БД тенанта, події, журнал викликів і
 * каталог послуг.
 */
final readonly class ToolKit
{
    public function __construct(
        public MasterContext $ctx,
        public TenantDb $db,
        public TurnEvents $events,
        public ToolCallLog $log,
        public AgentCatalog $catalog,
    ) {}
}
