<?php

namespace App\Modules\Ai\Jobs;

use App\Modules\Ai\Agent\MasterTurn;
use App\Platform\Tenancy\Jobs\ManualTenantTransactions;
use App\Platform\Tenancy\Jobs\TenantJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Хід агента майстра (арх. 8.5.1, 9.4; задача 1.5.5) у черзі ai-master (supervisor ai-master: timeout 70 с, одна
 * спроба). Ручні транзакції: STT і LLM викликаються поза транзакцією, БД — короткими блоками (MasterTurn). Хід не
 * перезапускається (tries = 1, арх. 8.2): повтор подвоїв би витрати, майстер повторює команду сам. Якщо задачу
 * зупинив таймаут Horizon, failed() позначає хід turn_timeout, щоб застосунок не чекав вічно.
 */
#[ManualTenantTransactions]
final class RunMasterTurn implements ShouldQueue, TenantJob
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 70;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $tenant, public readonly string $turnId)
    {
        $this->onQueue('ai-master');
    }

    public function tenantId(): string
    {
        return $this->tenant;
    }

    public function handle(MasterTurn $turn): void
    {
        $turn->run($this->tenant, $this->turnId);
    }

    public function failed(?Throwable $exception): void
    {
        app(MasterTurn::class)->abandon($this->tenant, $this->turnId);
    }
}
