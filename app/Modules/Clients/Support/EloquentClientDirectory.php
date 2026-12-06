<?php

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Contracts\ClientDirectory;
use App\Modules\Clients\Data\ClientSummary;
use App\Modules\Clients\Models\Client;

final class EloquentClientDirectory implements ClientDirectory
{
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
}
