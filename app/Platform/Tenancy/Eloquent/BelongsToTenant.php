<?php

namespace App\Platform\Tenancy\Eloquent;

use App\Platform\Tenancy\Exceptions\TenantMismatch;
use App\Platform\Tenancy\TenantContext;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;

/**
 * Модель тенантної таблиці (арх. 5.4). Перший бар'єр — Eloquent, другий — RLS у PostgreSQL.
 *
 * - глобальний скоуп TenantScope: кожен запит обмежено поточним тенантом;
 * - під час створення tenant_id заповнюється з TenantContext, а явно заданий чужий tenant_id — помилка;
 * - змінити tenant_id наявного рядка не можна.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(static function (Model $model): void {
            $tenantId = Container::getInstance()->make(TenantContext::class)->requireTenantId();
            $current = $model->getAttribute('tenant_id');

            if ($current === null) {
                $model->setAttribute('tenant_id', $tenantId);
            } elseif ($current !== $tenantId) {
                throw TenantMismatch::model($model::class);
            }
        });

        static::updating(static function (Model $model): void {
            if ($model->isDirty('tenant_id')) {
                throw TenantMismatch::model($model::class);
            }
        });
    }
}
