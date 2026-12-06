<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\MergeReason;
use Carbon\CarbonImmutable;

/**
 * Склейка клієнтів для API майстра (арх. 4.5): хто в кого, коли й чи вже роз'єднано, з обома картками після дії.
 */
final readonly class ClientMergeView
{
    public function __construct(
        public string $id,
        public string $fromClientId,
        public string $intoClientId,
        public MergeReason $reason,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $revertedAt,
        public ClientView $fromClient,
        public ClientView $intoClient,
    ) {}
}
