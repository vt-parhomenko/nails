<?php

namespace App\Modules\Clients\Support;

use App\Modules\Booking\Contracts\ClientAppointments;
use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Data\ClientSummary;
use App\Modules\Clients\Data\ClientView;
use App\Modules\Clients\Models\Client;
use App\Modules\Identity\Data\Member;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final readonly class EloquentClientDirectory implements ClientDirectory
{
    public function __construct(
        private ClientViews $views,
        private ClientSpokenNamesQuery $spokenNames,
        private ClientAppointments $appointments,
    ) {}

    public function summaries(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $result = [];

        foreach (Client::query()->whereKey(array_values(array_unique($clientIds)))->get(['id', 'display_name', 'phone_e164']) as $client) {
            $result[$client->id] = new ClientSummary($client->id, $client->display_name, $client->phone_e164);
        }

        return $result;
    }

    public function live(string $clientId): ?ClientSummary
    {
        $client = Client::query()
            ->whereKey($clientId)
            ->whereNull('merged_into_id')
            ->whereNull('erased_at')
            ->first(['id', 'display_name', 'phone_e164']);

        return $client === null ? null : new ClientSummary($client->id, $client->display_name, $client->phone_e164);
    }

    public function visibleTo(Member $member, string $clientId): ?ClientSummary
    {
        $client = $this->views->query($member)->find($clientId, ['clients.id', 'clients.display_name', 'clients.phone_e164']);

        return $client === null ? null : new ClientSummary($client->id, $client->display_name, $client->phone_e164);
    }

    public function visibleSummaries(Member $member, array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        $result = [];

        foreach ($this->views->query($member)->whereKey(array_values(array_unique($clientIds)))->get(['clients.id', 'clients.display_name', 'clients.phone_e164']) as $client) {
            $result[$client->id] = new ClientSummary($client->id, $client->display_name, $client->phone_e164);
        }

        return $result;
    }

    public function view(Member $member, string $clientId): ?ClientView
    {
        return $this->views->find($member, $clientId);
    }

    public function idsVisibleToStaff(string $staffId): Builder
    {
        // toBase() застосовує TenantScope: підзапит обмежено тенантом.
        $query = Client::query()->select('clients.id')->whereNull('clients.merged_into_id')->whereNull('clients.erased_at');
        VisibleToActor::constrainToStaff($query, 'clients', $staffId, $this->appointments);

        return $query->toBase();
    }

    public function blockedIds(array $clientIds): array
    {
        if ($clientIds === []) {
            return [];
        }

        /** @var list<string> */
        return Client::query()->whereKey(array_values(array_unique($clientIds)))->whereNotNull('blocked_at')
            ->orderBy('id')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->values()->all();
    }

    public function spokenNames(Member $member, CarbonImmutable $now, CarbonImmutable $since, int $limit): array
    {
        return $this->spokenNames->get($member, $now, $since, $limit);
    }
}
