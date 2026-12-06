<?php

namespace App\Modules\Booking\Support;

use App\Modules\Identity\Data\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Скоуп VisibleToActor для записів (арх. 5.6, задача 1.2.9): власник бачить записи всіх майстрів, майстер студії —
 * лише свої. Тенант обмежують TenantScope і RLS; цей скоуп — роль у студії, а не ізоляція.
 *
 * @implements Scope<Model>
 */
final readonly class VisibleToActor implements Scope
{
    public function __construct(private Member $member) {}

    public function apply(Builder $builder, Model $model): void
    {
        $staffId = $this->member->staffScope();

        if ($staffId !== null) {
            $builder->where($model->qualifyColumn('staff_id'), $staffId);
        }
    }
}
