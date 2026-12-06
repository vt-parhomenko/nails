<?php

namespace App\Modules\Billing\Support;

use App\Modules\Billing\Contracts\ModelCatalog;
use App\Modules\Billing\Data\AiModelInfo;
use App\Modules\Billing\Enums\AiModelKind;
use App\Platform\Support\Casts\PostgresTextArray;
use App\Platform\Tenancy\TenantDb;
use Illuminate\Database\DatabaseManager;
use stdClass;

/**
 * ai_models (глобальна таблиця, арх. 4.1) → AiModelInfo. Контекст тенанта не потрібен.
 */
final readonly class DatabaseModelCatalog implements ModelCatalog
{
    public function __construct(private DatabaseManager $db) {}

    public function model(string $modelId): ?AiModelInfo
    {
        $row = $this->db->connection(TenantDb::CONNECTION)->table('ai_models')->where('model_id', $modelId)->where('listed', true)->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        /** @var array<string, mixed> $pricing */
        $pricing = json_decode((string) $row->pricing, true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array{provider: string, tag: string, supported_parameters: list<string>, price_prompt: ?string, price_completion: ?string, context_length: ?int, safety_retention?: bool}> $endpoints */
        $endpoints = json_decode((string) $row->zdr_endpoints, true, flags: JSON_THROW_ON_ERROR);

        return new AiModelInfo(
            modelId: (string) $row->model_id,
            kind: AiModelKind::from((string) $row->kind),
            name: (string) $row->name,
            pricePrompt: self::decimal($row->price_prompt),
            priceCompletion: self::decimal($row->price_completion),
            priceRequest: self::decimal($row->price_request),
            priceCacheRead: self::decimal($row->price_cache_read),
            priceAudioSecond: self::decimal($row->price_audio_second),
            pricing: $pricing,
            contextLength: $row->context_length === null ? null : (int) $row->context_length,
            supportedParameters: PostgresTextArray::parse((string) $row->supported_parameters),
            zdrEndpoints: $endpoints,
        );
    }

    private static function decimal(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
