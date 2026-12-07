<?php

namespace App\Modules\Clients\Data;

/**
 * Новий клієнт від майстра (POST /api/v1/clients, арх. 4.5): ім'я, телефон E.164 (якщо відомий) і нотатки.
 */
final readonly class NewClient
{
    public function __construct(
        public string $displayName,
        public ?string $phoneE164 = null,
        public ?string $notes = null,
    ) {}
}
