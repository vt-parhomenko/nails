<?php

namespace App\Platform\Audit;

/**
 * Рядок action_log у момент вставки (ActionLog::record): з нього план агента виводить зворотну операцію для відкату
 * (ActionLogScope, арх. 8.5.6).
 */
final readonly class LoggedChange
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function __construct(
        public string $id,
        public string $entityType,
        public string $entityId,
        public string $operation,
        public ?array $before,
        public ?array $after,
        public ?int $versionAfter,
    ) {}
}
