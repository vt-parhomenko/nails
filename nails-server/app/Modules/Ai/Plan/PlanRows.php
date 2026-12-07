<?php

namespace App\Modules\Ai\Plan;

use App\Modules\Ai\Enums\ItemExecStatus;
use App\Modules\Ai\Enums\ItemValidation;
use App\Modules\Ai\Enums\PlanItemType;
use App\Modules\Ai\Enums\PlanOrigin;
use App\Modules\Ai\Enums\PlanStatus;
use App\Modules\Ai\Support\AgentTurnRows;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Читання й запис action_plans і action_items у транзакції тенанта (RLS; задача 1.5.6).
 */
final class PlanRows
{
    private const int JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public static function find(Connection $db, string $planId, bool $lock = false): ?ActionPlan
    {
        $query = $db->table('action_plans')->where('id', $planId);
        $row = ($lock ? $query->lockForUpdate() : $query)->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        $items = [];

        foreach ($db->table('action_items')->where('plan_id', $planId)->orderBy('seq')->get() as $item) {
            /** @var stdClass $item */
            $items[] = self::item($item);
        }

        return self::plan($row, $items);
    }

    /**
     * Плани за id без пунктів (журнал дій, задача 1.6.6): заголовок, походження, стан і відкат.
     *
     * @param  list<string>  $planIds
     * @return array<string, ActionPlan> за id плану
     */
    public static function findMany(Connection $db, array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $plans = [];

        foreach ($db->table('action_plans')->whereIn('id', array_values(array_unique($planIds)))->get() as $row) {
            /** @var stdClass $row */
            $plans[(string) $row->id] = self::plan($row, []);
        }

        return $plans;
    }

    /** План користувача (лише свій: власниця студії чужих планів теж не бачить). */
    public static function findForUser(Connection $db, string $planId, string $userId, bool $lock = false): ?ActionPlan
    {
        $plan = self::find($db, $planId, $lock);

        return $plan !== null && $plan->userId === $userId ? $plan : null;
    }

    /**
     * @param  array<string, mixed>  $values  колонки нового плану
     */
    public static function insert(Connection $db, array $values, CarbonImmutable $now): string
    {
        $at = AgentTurnRows::at($now);

        return (string) $db->table('action_plans')->insertGetId([...$values, 'created_at' => $at, 'updated_at' => $at]);
    }

    public static function insertItem(Connection $db, string $tenantId, string $planId, PlanItem $item, CarbonImmutable $now): void
    {
        $at = AgentTurnRows::at($now);
        $item->id = (string) $db->table('action_items')->insertGetId([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'seq' => $item->seq,
            'idempotency_key' => $planId.':'.$item->seq,
            ...self::itemColumns($item),
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    /**
     * Зберегти змінні поля пунктів (валідація, вибір, увімкнено, виконання).
     *
     * @param  list<PlanItem>  $items
     */
    public static function saveItems(Connection $db, array $items, CarbonImmutable $now): void
    {
        foreach ($items as $item) {
            $db->table('action_items')->where('id', $item->id)->update([...self::itemColumns($item), 'updated_at' => AgentTurnRows::at($now)]);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public static function update(Connection $db, string $planId, array $values, CarbonImmutable $now): void
    {
        if (array_key_exists('card', $values)) {
            $values['card'] = $values['card'] === null ? null : json_encode($values['card'], self::JSON);
        }

        if (array_key_exists('notices', $values)) {
            $values['notices'] = $values['notices'] === [] ? null : json_encode($values['notices'], self::JSON);
        }

        $db->table('action_plans')->where('id', $planId)->update([...$values, 'updated_at' => AgentTurnRows::at($now)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function itemColumns(PlanItem $item): array
    {
        return [
            'group_key' => $item->groupKey,
            'type' => $item->type->value,
            'params' => json_encode((object) $item->params, self::JSON),
            'validation_status' => $item->status->value,
            'validation' => json_encode((object) $item->validation, self::JSON),
            'options' => json_encode((object) $item->options, self::JSON),
            'selected_option' => $item->selectedOption,
            'enabled' => $item->enabled,
            'removed' => $item->removed,
            'exec_status' => $item->execStatus->value,
            'result' => $item->result === null ? null : json_encode((object) $item->result, self::JSON),
        ];
    }

    private static function item(stdClass $row): PlanItem
    {
        return new PlanItem(
            id: (string) $row->id,
            seq: (int) $row->seq,
            groupKey: (string) $row->group_key,
            type: PlanItemType::from((string) $row->type),
            params: self::object($row->params),
            status: ItemValidation::from((string) $row->validation_status),
            validation: self::object($row->validation),
            options: self::object($row->options),
            selectedOption: $row->selected_option === null ? null : (string) $row->selected_option,
            enabled: (bool) $row->enabled,
            removed: (bool) $row->removed,
            execStatus: ItemExecStatus::from((string) $row->exec_status),
            result: $row->result === null ? null : self::object($row->result),
        );
    }

    /**
     * @param  list<PlanItem>  $items
     */
    private static function plan(stdClass $row, array $items): ActionPlan
    {
        $moment = static fn (mixed $value): ?CarbonImmutable => $value === null ? null : CarbonImmutable::parse((string) $value);

        return new ActionPlan(
            id: (string) $row->id,
            tenantId: (string) $row->tenant_id,
            origin: PlanOrigin::from((string) $row->origin),
            status: PlanStatus::from((string) $row->status),
            version: (int) $row->version,
            turnId: $row->turn_id === null ? null : (string) $row->turn_id,
            sessionId: $row->session_id === null ? null : (string) $row->session_id,
            userId: $row->created_by_user_id === null ? null : (string) $row->created_by_user_id,
            staffId: $row->staff_id === null ? null : (string) $row->staff_id,
            title: $row->title === null ? null : (string) $row->title,
            expiresAt: $moment($row->expires_at),
            preconditionsHash: $row->preconditions_hash === null ? null : (string) $row->preconditions_hash,
            card: $row->card === null ? null : self::object($row->card),
            undoesPlanId: $row->undoes_plan_id === null ? null : (string) $row->undoes_plan_id,
            revertedByPlanId: $row->reverted_by_plan_id === null ? null : (string) $row->reverted_by_plan_id,
            confirmedAt: $moment($row->confirmed_at),
            executedAt: $moment($row->executed_at),
            createdAt: CarbonImmutable::parse((string) $row->created_at),
            items: $items,
            notices: $row->notices === null ? [] : self::notices($row->notices),
        );
    }

    /**
     * @return list<array{source: string, label: string, signals: list<string>}>
     */
    private static function notices(mixed $json): array
    {
        $notices = [];

        foreach (self::object($json) as $notice) {
            if (is_array($notice) && is_string($notice['source'] ?? null) && is_string($notice['label'] ?? null)) {
                $notices[] = ['source' => $notice['source'], 'label' => $notice['label'], 'signals' => array_values(array_filter((array) ($notice['signals'] ?? []), 'is_string'))];
            }
        }

        return $notices;
    }

    /**
     * @return array<string, mixed>
     */
    private static function object(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
}
