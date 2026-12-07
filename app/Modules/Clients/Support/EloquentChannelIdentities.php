<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Contracts\ChannelIdentities;
use App\Modules\Clients\Data\ChannelIdentityView;

/** Реалізація контракту ChannelIdentities поверх ChannelIdentityViews (scoped, арх. 3.2). */
final readonly class EloquentChannelIdentities implements ChannelIdentities
{
    public function __construct(private ChannelIdentityViews $views) {}

    public function find(string $identityId): ?ChannelIdentityView
    {
        return $this->views->find($identityId);
    }

    public function findMany(array $identityIds): array
    {
        return $this->views->findMany($identityIds);
    }

    public function forClients(array $clientIds): array
    {
        return $this->views->forClients($clientIds);
    }
}
