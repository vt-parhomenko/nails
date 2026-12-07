<?php

namespace App\Modules\Messaging\Actions;

use App\Modules\Messaging\Data\InboundEnvelope;
use App\Modules\Messaging\Enums\InboundSource;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

/**
 * Вхідні події вебхука в inbound_events (арх. 13.1, кроки 4–5; задача 2.1.1): INSERT … ON CONFLICT DO NOTHING за
 * (тенант, джерело, акаунт, зовнішній id) — повторна доставка того самого update_id нічого не додає. Повертає id лише
 * нових подій: на них викликач ставить задачу ProcessInboundEvent (після коміту, queue.after_commit).
 */
final class RecordInboundEvents
{
    /**
     * @param  list<InboundEnvelope>  $envelopes
     * @return list<string> id нових подій у порядку надходження
     */
    public function handle(Connection $db, string $tenantId, InboundSource $source, ?string $accountId, array $envelopes): array
    {
        $created = [];

        foreach ($envelopes as $envelope) {
            $row = $db->selectOne(<<<'SQL'
                insert into inbound_events (id, tenant_id, source, channel_account_id, external_event_id, type, payload, received_at)
                values (?, ?, ?, ?, ?, ?, ?::jsonb, now())
                on conflict on constraint inbound_events_dedupe do nothing
                returning id
                SQL, [
                (string) Str::uuid7(), $tenantId, $source->value, $accountId, $envelope->externalEventId, $envelope->type,
                json_encode((object) $envelope->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);

            if (is_object($row) && is_string($row->id ?? null)) {
                $created[] = $row->id;
            }
        }

        return $created;
    }
}
