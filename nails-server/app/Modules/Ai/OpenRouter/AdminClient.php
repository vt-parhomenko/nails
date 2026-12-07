<?php

namespace App\Modules\Ai\OpenRouter;

use App\Modules\Ai\Data\Generation;
use App\Modules\Ai\Data\KeyUsage;
use App\Modules\Ai\Support\UsdMicros;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Запити до OpenRouter з ключем (арх. 8.2, рішення 1.5.1): метадані генерації (/generation — фактична вартість без
 * usage.cost), поточний ключ (/key) і Management API ключів (/keys, /keys/{hash} — ліміти й витрати prod, nonprod,
 * bench). Відкритий каталог (/models, /endpoints/zdr, /audio/transcriptions/models) читає Billing (OpenRouterCatalog).
 * Ключі — лише з оточення (config ai.providers.openrouter.key, ai.openrouter.management_key).
 */
final readonly class AdminClient
{
    public function __construct(private HttpFactory $http) {}

    /**
     * @throws OpenRouterAdminError
     */
    public function generation(string $id): ?Generation
    {
        $response = $this->runtime()->get('/generation', ['id' => $id]);

        if ($response->status() === 404) {
            return null;
        }

        $data = $this->data($response, '/generation');
        $cost = UsdMicros::fromJson($data['total_cost'] ?? null);

        if ($cost === null) {
            throw new OpenRouterAdminError('/generation', $response->status(), 'no total_cost');
        }

        return new Generation(
            id: is_string($data['id'] ?? null) ? $data['id'] : $id,
            totalCostMicros: $cost,
            model: is_string($data['model'] ?? null) ? $data['model'] : null,
            provider: is_string($data['provider_name'] ?? null) ? $data['provider_name'] : null,
        );
    }

    /**
     * Ключ, яким працює цей сервер (на продакшні — prod).
     *
     * @throws OpenRouterAdminError
     */
    public function currentKey(): KeyUsage
    {
        return self::keyUsage($this->data($this->runtime()->get('/key'), '/key'));
    }

    /**
     * @throws OpenRouterAdminError
     */
    public function key(string $hash): KeyUsage
    {
        return self::keyUsage($this->data($this->management()->get('/keys/'.rawurlencode($hash)), '/keys/{hash}'));
    }

    /**
     * @return list<KeyUsage>
     *
     * @throws OpenRouterAdminError
     */
    public function keys(): array
    {
        $response = $this->management()->get('/keys');
        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data) || ! array_is_list($data)) {
            throw new OpenRouterAdminError('/keys', $response->status(), self::error($response));
        }

        return array_map(self::keyUsage(...), array_values(array_filter($data, 'is_array')));
    }

    /**
     * Щоденний ліміт ключа в доларах, скидання опівночі UTC (арх. 8.2).
     *
     * @throws OpenRouterAdminError
     */
    public function setDailyLimit(string $hash, int $limitMicros): KeyUsage
    {
        $response = $this->management()->patch('/keys/'.rawurlencode($hash), [
            'limit' => UsdMicros::toUsd($limitMicros),
            'limit_reset' => 'daily',
        ]);

        return self::keyUsage($this->data($response, '/keys/{hash}'));
    }

    public function hasManagementKey(): bool
    {
        return self::secret('ai.openrouter.management_key') !== null;
    }

    private function runtime(): PendingRequest
    {
        return $this->request(self::secret('ai.providers.openrouter.key') ?? throw new OpenRouterAdminError('/key', 0, 'OPENROUTER_API_KEY is not set'));
    }

    private function management(): PendingRequest
    {
        return $this->request(self::secret('ai.openrouter.management_key') ?? throw new OpenRouterAdminError('/keys', 0, 'OPENROUTER_MANAGEMENT_KEY is not set'));
    }

    private function request(string $key): PendingRequest
    {
        return $this->http->baseUrl(config()->string('ai.openrouter.base_url'))
            ->acceptJson()
            ->withToken($key)
            ->connectTimeout(config()->integer('ai.http.connect_timeout', 5))
            ->timeout(20);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws OpenRouterAdminError
     */
    private function data(Response $response, string $path): array
    {
        $data = $response->successful() ? $response->json('data') : null;

        if (! is_array($data)) {
            throw new OpenRouterAdminError($path, $response->status(), self::error($response));
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function keyUsage(array $data): KeyUsage
    {
        return new KeyUsage(
            hash: is_string($data['hash'] ?? null) ? $data['hash'] : null,
            label: is_string($data['label'] ?? null) ? $data['label'] : null,
            usageMicros: UsdMicros::fromJson($data['usage'] ?? 0) ?? 0,
            usageDailyMicros: UsdMicros::fromJson($data['usage_daily'] ?? 0) ?? 0,
            limitMicros: UsdMicros::fromJson($data['limit'] ?? null),
            limitReset: is_string($data['limit_reset'] ?? null) ? $data['limit_reset'] : null,
            disabled: ($data['disabled'] ?? false) === true,
        );
    }

    private static function error(Response $response): string
    {
        $message = $response->json('error.message');

        return is_string($message) ? mb_substr($message, 0, 200) : "HTTP {$response->status()}";
    }

    private static function secret(string $key): ?string
    {
        $value = config($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
