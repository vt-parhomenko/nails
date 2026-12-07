<?php

namespace App\Modules\Messaging\Data;

/**
 * Одна вхідна подія вебхука для inbound_events (арх. 13.1, крок 4): зовнішній id (update_id Telegram, id DLR TurboSMS —
 * ключ дедуплікації повторних доставок), сирий тип драйвера й payload. Розбирає подію вже задача ProcessInboundEvent.
 */
final readonly class InboundEnvelope
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $externalEventId,
        public string $type,
        public array $payload,
    ) {}
}
