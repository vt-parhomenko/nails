<?php

namespace App\Modules\Clients\Data;

/**
 * Клієнт, знайдений або створений за телефоном (арх. 4.5): id, чи в чорному списку, чи створений щойно.
 */
final readonly class ClientRef
{
    public function __construct(
        public string $id,
        public bool $isBlocked,
        public bool $created,
    ) {}
}
