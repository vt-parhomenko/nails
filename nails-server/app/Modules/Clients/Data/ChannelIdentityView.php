<?php

namespace App\Modules\Clients\Data;

use App\Modules\Clients\Enums\IdentityChannel;
use App\Modules\Clients\Enums\IdentityLinkStatus;
use App\Modules\Clients\Enums\IdentityPhoneSource;
use Carbon\CarbonImmutable;

/**
 * Ідентичність клієнта в каналі (channel_identities, арх. 4.5) для інших модулів і API: драйвер каналу (кому й чи
 * можна писати), видимість записів (link_status), картка клієнта («Telegram ✓», «Кандидат»).
 */
final readonly class ChannelIdentityView
{
    public function __construct(
        public string $id,
        public IdentityChannel $channel,
        public ?string $channelAccountId,
        public string $externalUserId,
        public ?string $clientId,
        public IdentityLinkStatus $linkStatus,
        public ?string $displayName,
        public ?string $username,
        public ?string $phoneE164,
        public ?IdentityPhoneSource $phoneSource,
        public ?CarbonImmutable $phoneVerifiedAt,
        public bool $canMessage,
        public ?CarbonImmutable $startedAt,
        public ?CarbonImmutable $blockedBotAt,
        public ?CarbonImmutable $lastInboundAt,
        public CarbonImmutable $createdAt,
    ) {}

    /** Бот може написати першим: клієнт починав чат чи дав дозвіл і не заблокував бота (арх. 13.2). */
    public function reachable(): bool
    {
        return $this->canMessage && $this->blockedBotAt === null;
    }
}
