<?php

namespace App\Modules\Messaging\Data;

use App\Modules\Messaging\Enums\InboundSource;
use Carbon\CarbonImmutable;

/** Збережена вхідна подія (рядок inbound_events) для ChannelDriver::parseInbound(). */
final readonly class StoredInboundEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public InboundSource $source,
        public ?string $channelAccountId,
        public string $externalEventId,
        public string $type,
        public array $payload,
        public CarbonImmutable $receivedAt,
    ) {}
}
