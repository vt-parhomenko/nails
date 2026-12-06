<?php

namespace App\Modules\Catalog\Actions;

use App\Modules\Catalog\Data\NewService;
use App\Modules\Catalog\Enums\ServiceKind;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Основна послуга тенанта (арх. 4.3) — мінімум для зрізу (демо-тенант). Для позиції довідника сервер сам
 * заповнює catalog_service_id і catalog_category_id; назву, ціну й тривалість задає майстер.
 * Повне керування послугами (комбо, додаткові, перевизначення, API) — задача 1.2.1.
 *
 * Працює на з'єднанні й у транзакції викликача: під nails_app — у TenantDb::run($tenantId, …), де RLS перевіряє
 * tenant_id; demo:seed — у транзакції pgsql_ops разом зі створенням тенанта, щоб демо з'являлося атомарно.
 */
final class CreateService
{
    public function handle(Connection $db, string $tenantId, NewService $data): string
    {
        $catalog = null;

        if ($data->catalogCode !== null) {
            $catalog = $db->table('catalog_services')
                ->where('code', $data->catalogCode)
                ->where('is_active', true)
                ->first(['id', 'category_id']);

            if ($catalog === null) {
                throw new InvalidArgumentException("Unknown or inactive catalog service [{$data->catalogCode}].");
            }
        }

        $id = (string) Str::uuid7();

        $db->table('services')->insert([
            'id' => $id,
            'tenant_id' => $tenantId,
            'kind' => ServiceKind::Main->value,
            'catalog_service_id' => $catalog?->id,
            'catalog_category_id' => $catalog?->category_id,
            'name' => $data->name,
            'duration_min' => $data->durationMin,
            'price_amount' => $data->priceAmount,
            'buffer_before_min' => $data->bufferBeforeMin,
            'buffer_after_min' => $data->bufferAfterMin,
            'position' => $data->position,
            'created_at' => $db->raw('now()'),
            'updated_at' => $db->raw('now()'),
        ]);

        return $id;
    }
}
