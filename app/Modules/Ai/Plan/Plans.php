<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Identity\Data\Member;
use App\Modules\Tenants\Contracts\TenantDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use RuntimeException;

/**
 * Спільні кроки плану для агента, правок і підтвердження (задача 1.5.6): прогін від імені учасника, пробна перевірка
 * з передумовами, збереження пунктів і картки.
 */
final readonly class Plans
{
    public function __construct(
        private PlanRunner $runner,
        private CardRenderer $cards,
        private TenantDirectory $tenants,
    ) {}

    public function run(Connection $db, Member $member, CarbonImmutable $now, bool $dryRun = true): PlanRun
    {
        $tenant = $this->tenants->profile($member->tenantId) ?? throw new RuntimeException('The tenant of a plan is not visible.');

        return new PlanRun($db, $member, $tenant, $now, $dryRun);
    }

    /**
     * Пробний прогін усіх активних пунктів і стан передумов (preconditions_hash) — у пам'яті плану.
     */
    public function revalidate(PlanRun $run, ActionPlan $plan): void
    {
        $plan->preconditionsHash = $this->runner->state($run, $plan);
        $this->runner->validate($run, $plan);
    }

    /**
     * Зберегти пункти, нову картку й поля плану.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed> картка
     */
    public function save(PlanRun $run, ActionPlan $plan, array $values = []): array
    {
        $plan->title = $this->cards->title($plan);
        $card = $this->cards->render($plan, $run->now, $run->timezone());
        $plan->card = $card;
        PlanRows::saveItems($run->db, $plan->items, $run->now);
        PlanRows::update($run->db, $plan->id, [
            'version' => $plan->version,
            'title' => mb_substr($plan->title, 0, 300),
            'preconditions_hash' => $plan->preconditionsHash,
            'card' => $card,
            'notices' => $plan->notices,
            ...$values,
        ], $run->now);

        return $card;
    }

    /**
     * @return array<string, mixed>
     */
    public function card(ActionPlan $plan, CarbonImmutable $now, string $timezone): array
    {
        return $this->cards->render($plan, $now, $timezone);
    }

    public function runner(): PlanRunner
    {
        return $this->runner;
    }

    public function cards(): CardRenderer
    {
        return $this->cards;
    }
}
