<?php

namespace App\Modules\Tenants\Actions;

use App\Modules\Tenants\Contracts\TenantDirectory;
use App\Modules\Tenants\Events\LandingChanged;
use App\Modules\Tenants\Support\LandingRows;
use App\Platform\Audit\ActionLog;
use App\Platform\Audit\ActorKind;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Порядок портфоліо (PUT /portfolio/order, арх. 7.4): перелік має містити рівно всі фото тенанта, кожне один раз —
 * інакше 422 (фото тим часом додали чи видалили, або id чужий). Позиції стають 0..n−1 за переліком. Той самий порядок —
 * нічого не пишеться; інакше action_log portfolio.reorder і LandingChanged (purge).
 */
final readonly class ReorderPortfolio
{
    public function __construct(
        private TenantDirectory $tenants,
        private Dispatcher $events,
    ) {}

    /**
     * @param  list<string>  $ids
     *
     * @throws ValidationException
     */
    public function handle(Connection $db, string $tenantId, array $ids, ActorKind $actor, ?string $actorId, ?string $userId = null): void
    {
        LandingRows::lock($db, $tenantId);
        $current = $db->table('portfolio_items')->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $sorted = $ids;
        $known = $current;
        sort($sorted);
        sort($known);

        if ($sorted !== $known) {
            throw ValidationException::withMessages(['ids' => __('tenants.portfolio.order_mismatch')]);
        }

        if ($ids === $current) {
            return;
        }

        foreach ($ids as $position => $id) {
            $db->table('portfolio_items')->where('id', $id)->update(['position' => $position, 'updated_at' => $db->raw('now()')]);
        }

        ActionLog::record(
            $db,
            $tenantId,
            $actor,
            $actorId,
            entityType: 'landing',
            entityId: $tenantId,
            operation: 'portfolio.reorder',
            before: ['ids' => $current],
            after: ['ids' => $ids],
            userId: $userId,
        );

        $this->events->dispatch(new LandingChanged($tenantId, $this->tenants->profile($tenantId)->slug ?? throw new LogicException('The tenant is not visible.')));
    }
}
