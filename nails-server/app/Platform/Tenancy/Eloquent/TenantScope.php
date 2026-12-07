<?php

namespace App\Platform\Tenancy\Eloquent;

use App\Platform\Tenancy\TenantContext;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Перший бар'єр ізоляції (арх. 5.4): WHERE tenant_id = <поточний тенант>.
 *
 * Тенант читається з TenantContext у момент виконання запиту, а не під час побудови моделі.
 * Без контексту запит не виконується (MissingTenantContext), а не повертає «все».
 *
 * @implements Scope<Model>
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $tenantId = Container::getInstance()->make(TenantContext::class)->requireTenantId();

        $builder->where($model->qualifyColumn('tenant_id'), $tenantId);
    }
}
