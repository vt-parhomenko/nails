<?php

namespace App\Platform\Tenancy\Jobs;

use App\Platform\Tenancy\Exceptions\MissingTenantContext;
use App\Platform\Tenancy\TenantContext;
use App\Platform\Tenancy\TenantDb;
use Closure;
use Error;
use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use ReflectionClass;
use Throwable;

/**
 * Запускає TenantJob у контексті її тенанта (арх. 5.5).
 *
 * Зареєстровано глобально як пайп Bus (TenancyServiceProvider, Bus::pipeThrough), тож проходить через
 * кожне виконання команди чи задачі — з черги (Horizon), dispatchSync і dispatchNow — і не залежить від того,
 * чи не забув автор задачі оголосити middleware. Задачі без TenantJob пропускає без змін.
 *
 * - tenantId() порожній чи некоректний → задача не виконується: queued-задача одразу failed (без повторів),
 *   синхронна кидає MissingTenantContext.
 * - Звичайна задача: TenantContext + TenantDb::run() навколо handle(), тобто одна транзакція тенанта.
 * - #[ManualTenantTransactions]: лише TenantContext; БД — блоками TenantDb::run() у самій задачі.
 * - Після задачі контекст повертається до попереднього стану (порожнього у воркері).
 *
 * Сервіси беремо з поточного контейнера під час виконання, а не через конструктор: пайпи Bus
 * резолвить контейнер диспетчера, який в Octane не є пісочницею поточного запиту.
 */
final class RunAsTenant
{
    public function handle(object $command, Closure $next): mixed
    {
        if (! $command instanceof TenantJob) {
            return $next($command);
        }

        $tenantId = $this->tenantIdOf($command);

        if ($tenantId === null) {
            $exception = MissingTenantContext::forJob($command);

            if ($this->failQueuedJob($command, $exception)) {
                return null;
            }

            throw $exception;
        }

        $container = Container::getInstance();

        if ((new ReflectionClass($command))->getAttributes(ManualTenantTransactions::class) !== []) {
            return $container->make(TenantContext::class)->within($tenantId, fn (): mixed => $next($command));
        }

        // TenantDb::run() сам ставить і знімає TenantContext.
        return $container->make(TenantDb::class)->run($tenantId, fn (): mixed => $next($command));
    }

    private function tenantIdOf(TenantJob $job): ?string
    {
        try {
            $tenantId = $job->tenantId();
        } catch (Error) {
            // Типізована властивість tenantId так і не була ініціалізована.
            return null;
        }

        return TenantContext::isValidId($tenantId) ? $tenantId : null;
    }

    /**
     * Queued-задача (InteractsWithQueue) позначається failed одразу: повтори нічого не змінять.
     */
    private function failQueuedJob(object $command, Throwable $exception): bool
    {
        if (! method_exists($command, 'fail') || ! property_exists($command, 'job')) {
            return false;
        }

        $job = $command->job;

        if (! $job instanceof Job || $job instanceof SyncJob) {
            return false;
        }

        $command->fail($exception);

        return true;
    }
}
