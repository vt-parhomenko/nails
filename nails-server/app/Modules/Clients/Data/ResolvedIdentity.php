<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\IdentityLinkStatus;

/**
 * Результат ResolveChannelIdentity: ідентичність, її клієнт і статус прив'язки; чи її щойно створено; клієнт, якого
 * склеєно в клієнта ідентичності за підтвердженим телефоном (client_merges.reason = verified_phone), якщо так сталося.
 */
final readonly class ResolvedIdentity
{
    public function __construct(
        public string $identityId,
        public ?string $clientId,
        public IdentityLinkStatus $linkStatus,
        public bool $created,
        public ?string $mergedClientId = null,
    ) {}
}
