<?php

namespace App\Platform\EdgeCache;

use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Purge за URL через API Cloudflare (арх. 11.3): POST /zones/{zone_id}/purge_cache {"files": [...]}, токен API з правом
 * Zone → Cache Purge (CLOUDFLARE_API_TOKEN) і id зони домену (CLOUDFLARE_ZONE_ID) видає замовник (Z1–Z3).
 * Клієнт власний, на Laravel HTTP client (арх. 2.1). До 30 URL в одному запиті — ліміт тарифу Free.
 */
final readonly class CloudflareEdgeCache implements EdgeCache
{
    public const string API_URL = 'https://api.cloudflare.com/client/v4';

    public const int URLS_PER_REQUEST = 30;

    public function __construct(
        private HttpFactory $http,
        private string $zoneId,
        private string $apiToken,
    ) {}

    public function purge(array $urls): void
    {
        foreach (array_chunk(array_values(array_unique($urls)), self::URLS_PER_REQUEST) as $chunk) {
            $response = $this->http
                ->withToken($this->apiToken)
                ->acceptJson()
                ->connectTimeout(3)
                ->timeout(10)
                ->post(self::API_URL.'/zones/'.rawurlencode($this->zoneId).'/purge_cache', ['files' => $chunk]);

            if (! $response->successful() || $response->json('success') !== true) {
                // Без тіла відповіді: у журнал іде лише статус, задача повториться (арх. 9.4).
                throw new RuntimeException("Cloudflare cache purge failed with HTTP {$response->status()}.");
            }
        }
    }
}
