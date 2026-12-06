<?php

namespace App\Modules\Clients\Data;

/**
 * Клієнт у списках: ім'я, як його записав майстер (display_name), і телефон E.164, якщо відомий.
 * Для анонімізованого клієнта (erased_at) ім'я вже знеособлене, а телефону немає (арх. 4.5).
 */
final readonly class ClientSummary
{
    public function __construct(
        public string $id,
        public string $displayName,
        public ?string $phoneE164,
    ) {}
}
