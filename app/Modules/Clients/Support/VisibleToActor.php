<?php

namespace App\Modules\Clients\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Identity\Data\Member;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Скоуп VisibleToActor для клієнтів (арх. 5.6): власник бачить усіх клієнтів тенанта, майстер студії — лише тих, що
 * мають записи до нього (минулі чи майбутні, у будь-якому статусі), і тих, кого він створив. Тенант обмежують
 * TenantScope і RLS; цей скоуп — роль у студії, а не ізоляція.
 *
 * @implements Scope<Model>
 */
final readonly class VisibleToActor implements Scope
{
    public function __construct(
        private Member $member,
        private ClientAppointments $appointments,
    ) {}

    public function apply(Builder $builder, Model $model): void
    {
        if ($this->member->isOwner()) {
            return;
        }

        $table = $model->getTable();
        $staffId = $this->member->staffId;

        $builder->where(fn (Builder $query) => $query
            ->where("{$table}.created_by_staff_id", $staffId)
            ->orWhereIn("{$table}.id", $this->appointments->clientIdsOfStaff($staffId)));
    }
}
