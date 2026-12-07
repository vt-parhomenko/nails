<?php

namespace App\Modules\Ai\OpenRouter;

use Illuminate\Http\Client\PendingRequest;
use Laravel\Ai\Gateway\OpenRouter\OpenRouterGateway;
use Laravel\Ai\Providers\Provider;
use Throwable;

/**
 * HTTP-шлюз OpenRouter з laravel/ai 1.5.0 з двома змінами під арх. 8.2:
 * - власних повторів SDK немає (він повторював 429/503 з Retry-After ≤ 10 с, що з'їдало б бюджет часу ходу): один
 *   повтор з паузою 0,5–1,5 с робить MeteredStep / OpenRouterSttGateway, лише якщо дозволяє межа ходу;
 * - таймаут з'єднання — ai.http.connect_timeout (5 с) поруч із таймаутом запиту кроку.
 */
final class NailsOpenRouterGateway extends OpenRouterGateway
{
    protected function retryAfterSeconds(Throwable $exception): ?int
    {
        return null;
    }

    protected function client(Provider $provider, ?int $timeout = null): PendingRequest
    {
        return $this->createClient(
            $this->baseUrl($provider),
            array_filter([
                'Authorization' => 'Bearer '.$provider->providerCredentials()['key'],
                'X-OpenRouter-Title' => $provider->additionalConfiguration()['x_title'] ?? null,
            ]),
            [],
            $timeout ?? 60,
        )->connectTimeout(config()->integer('ai.http.connect_timeout', 5));
    }
}
