<?php

namespace App\Platform\Tenancy;

/**
 * Акаунт каналу за uuid з адреси вебхука (ChannelAccountResolver::resolve(), задача 2.1.1): тенант, вид каналу
 * (telegram, viber), SHA-256 секрету вебхука (null — вебхук ще не встановлено) і статус акаунта.
 */
final readonly class ResolvedChannelAccount
{
    public function __construct(
        public string $tenantId,
        public string $accountId,
        public string $channel,
        public ?string $webhookSecretHash,
        public string $status,
    ) {}
}
