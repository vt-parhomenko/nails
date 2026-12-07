<?php

namespace App\Modules\Booking\Support;

use App\Modules\Clients\Data\ChannelIdentityView;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Скоуп записів, які бачить ідентичність каналу (арх. 4.5, 7.5; задача 2.1.1): надійно прив'язана (verified, by_staff) —
 * записи свого клієнта й створені нею; кандидат і неприв'язана — лише створені нею. Тенант обмежують TenantScope і RLS.
 *
 * @implements Scope<Model>
 */
final readonly class VisibleToIdentity implements Scope
{
    public function __construct(private ChannelIdentityView $identity) {}

    public function apply(Builder $builder, Model $model): void
    {
        $identity = $this->identity;

        $builder->where(function (Builder $query) use ($model, $identity): void {
            $query->where($model->qualifyColumn('channel_identity_id'), $identity->id);

            if ($identity->linkStatus->trusted() && $identity->clientId !== null) {
                $query->orWhere($model->qualifyColumn('client_id'), $identity->clientId);
            }
        });
    }
}
