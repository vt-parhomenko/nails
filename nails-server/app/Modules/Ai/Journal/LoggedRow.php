<?php

namespace App\Modules\Ai\Journal;

use App\Platform\Audit\ActorKind;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * Рядок action_log, як його читає журнал дій (задача 1.6.6): before/after розібрано в масиви, актор — перелік.
 */
final readonly class LoggedRow
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function __construct(
        public string $id,
        public CarbonImmutable $occurredAt,
        public ActorKind $actor,
        public ?string $actorId,
        public ?string $userId,
        public ?string $planId,
        public string $entityType,
        public string $entityId,
        public string $operation,
        public array $before,
        public array $after,
        public bool $reversible,
    ) {}

    public static function fromDatabase(stdClass $row): self
    {
        return new self(
            id: (string) $row->id,
            occurredAt: CarbonImmutable::parse((string) $row->occurred_at),
            actor: ActorKind::from((string) $row->actor_type),
            actorId: $row->actor_id === null ? null : (string) $row->actor_id,
            userId: $row->user_id === null ? null : (string) $row->user_id,
            planId: $row->plan_id === null ? null : (string) $row->plan_id,
            entityType: (string) $row->entity_type,
            entityId: (string) $row->entity_id,
            operation: (string) $row->operation,
            before: self::state($row->before),
            after: self::state($row->after),
            reversible: (bool) $row->reversible,
        );
    }

    /** Стан сутності: після зміни поверх стану до неї (для зміни — лише змінені поля). */
    public function value(string $key): mixed
    {
        return $this->after[$key] ?? $this->before[$key] ?? null;
    }

    public function string(string $key): ?string
    {
        $value = $this->value($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function state(mixed $json): array
    {
        if (! is_string($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
