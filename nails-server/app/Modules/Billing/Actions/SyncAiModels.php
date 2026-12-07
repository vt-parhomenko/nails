<?php

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Data\ModelSync;
use App\Modules\Billing\Support\CreditCalendar;
use App\Platform\Support\Casts\PostgresTextArray;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use InvalidArgumentException;

/**
 * Каталог OpenRouter → ai_models (openrouter:sync-models щодня о 04:00, арх. 8.2, 9.5): upsert за model_id — рядок
 * змінюється лише тоді, коли змінилися ціни, параметри чи ZDR-ендпоінти; модель, якої в каталозі вже немає, отримує
 * listed = false (рядки не видаляються). Глобальна таблиця: пише планувальник під nails_app без контексту тенанта.
 */
final class SyncAiModels
{
    private const array CONTENT = [
        'kind', 'name', 'price_prompt', 'price_completion', 'price_request', 'price_cache_read', 'price_audio_second',
        'pricing', 'context_length', 'supported_parameters', 'zdr', 'zdr_endpoints', 'listed',
    ];

    /**
     * @param  list<AiModelInfo>  $models
     */
    public function handle(Connection $db, array $models, CarbonImmutable $now): ModelSync
    {
        if ($models === []) {
            throw new InvalidArgumentException('Refusing to sync an empty model catalog.');
        }

        $set = implode(', ', array_map(fn (string $column): string => "{$column} = excluded.{$column}", self::CONTENT));
        $old = implode(', ', array_map(fn (string $column): string => "m.{$column}", self::CONTENT));
        $new = implode(', ', array_map(fn (string $column): string => "excluded.{$column}", self::CONTENT));
        $sql = <<<SQL
            insert into ai_models as m (model_id, kind, name, price_prompt, price_completion, price_request, price_cache_read,
                                        price_audio_second, pricing, context_length, supported_parameters, zdr, zdr_endpoints,
                                        listed, synced_at)
            values (?, ?, ?, ?::numeric, ?::numeric, ?::numeric, ?::numeric, ?::numeric, ?::jsonb, ?, ?::text[], ?, ?::jsonb, true, ?)
            on conflict (model_id) do update set {$set}, synced_at = excluded.synced_at
             where ({$old}) is distinct from ({$new})
            returning (xmax = 0) as inserted
            SQL;

        $syncedAt = CreditCalendar::moment($now);
        $inserted = 0;
        $updated = 0;

        foreach ($models as $model) {
            $row = $db->selectOne($sql, [
                $model->modelId,
                $model->kind->value,
                $model->name,
                $model->pricePrompt,
                $model->priceCompletion,
                $model->priceRequest,
                $model->priceCacheRead,
                $model->priceAudioSecond,
                json_encode((object) $model->pricing, JSON_THROW_ON_ERROR),
                $model->contextLength,
                PostgresTextArray::format($model->supportedParameters),
                $model->zdr(),
                json_encode($model->zdrEndpoints, JSON_THROW_ON_ERROR),
                $syncedAt,
            ]);

            if ($row !== null) {
                $row->inserted ? $inserted++ : $updated++;
            }
        }

        $ids = array_map(fn (AiModelInfo $model): string => $model->modelId, $models);
        $unlisted = $db->table('ai_models')->where('listed', true)->whereNotIn('model_id', $ids)->update(['listed' => false, 'synced_at' => $syncedAt]);
        $db->table('ai_models')->whereIn('model_id', $ids)->update(['synced_at' => $syncedAt]);

        return new ModelSync($inserted, $updated, $unlisted, count($models));
    }
}
