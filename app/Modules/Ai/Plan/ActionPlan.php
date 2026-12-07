<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use Carbon\CarbonImmutable;

/**
 * План дій (action_plans з пунктами, арх. 4.8, 8.5.4; задача 1.5.6). Прострочений план (proposed після expires_at)
 * рядком може лишатися proposed: стан рахує effectiveStatus().
 */
final class ActionPlan
{
    /**
     * @param  list<PlanItem>  $items  за seq
     * @param  array<string, mixed>|null  $card
     * @param  list<array{source: string, label: string, signals: list<string>}>  $notices  підозрілий текст від клієнток (1.5.8)
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public PlanOrigin $origin,
        public PlanStatus $status,
        public int $version,
        public ?string $turnId,
        public ?string $sessionId,
        public ?string $userId,
        public ?string $staffId,
        public ?string $title,
        public ?CarbonImmutable $expiresAt,
        public ?string $preconditionsHash,
        public ?array $card,
        public ?string $undoesPlanId,
        public ?string $revertedByPlanId,
        public ?CarbonImmutable $confirmedAt,
        public ?CarbonImmutable $executedAt,
        public CarbonImmutable $createdAt,
        public array $items = [],
        public array $notices = [],
    ) {}

    public function effectiveStatus(CarbonImmutable $now): PlanStatus
    {
        return $this->status === PlanStatus::Proposed && $this->expiresAt !== null && $this->expiresAt->lessThanOrEqualTo($now)
            ? PlanStatus::Expired
            : $this->status;
    }

    public function item(int $seq): ?PlanItem
    {
        foreach ($this->items as $item) {
            if ($item->seq === $seq) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Пункти, що беруть участь у плані (не прибрані й увімкнені).
     *
     * @return list<PlanItem>
     */
    public function activeItems(): array
    {
        return array_values(array_filter($this->items, static fn (PlanItem $item): bool => $item->active()));
    }

    /**
     * Видимі в картці пункти (не прибрані уточненням).
     *
     * @return list<PlanItem>
     */
    public function visibleItems(): array
    {
        return array_values(array_filter($this->items, static fn (PlanItem $item): bool => ! $item->removed));
    }

    public function nextSeq(): int
    {
        return array_reduce($this->items, static fn (int $max, PlanItem $item): int => max($max, $item->seq), 0) + 1;
    }

    /** Чи можна підтвердити: є увімкнені пункти і серед них немає needs_input і conflict. */
    public function confirmable(): bool
    {
        $active = $this->activeItems();

        return $active !== [] && array_filter($active, static fn (PlanItem $item): bool => $item->status->blocksConfirm()) === [];
    }
}
