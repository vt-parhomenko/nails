<?php

namespace App\Platform\Realtime;

use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * Публікація в хаб Mercure за специфікацією (арх. 7.7): HTTP POST application/x-www-form-urlencoded на внутрішню адресу
 * хаба (MERCURE_URL, http://app:8080/.well-known/mercure) з JWT видавця. Так публікують Horizon і artisan: поза
 * FrankenPHP функції mercure_publish() немає. Клієнт власний, на Laravel HTTP client, без symfony/mercure (арх. 2.1).
 */
final readonly class MercurePublisher implements RealtimePublisher
{
    public function __construct(
        private HttpFactory $http,
        private MercureTokens $tokens,
        private string $hubUrl,
    ) {}

    public function publish(RealtimeUpdate $update): void
    {
        // topic повторюється (перший — канонічний, решта — альтернативні); http_build_query дав би topic[0]=…
        $fields = array_map(static fn (string $topic): array => ['topic', $topic], $update->topics);
        $fields[] = ['type', $update->type];
        $fields[] = ['data', json_encode($update->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)];
        $fields[] = ['private', 'on'];

        $body = implode('&', array_map(static fn (array $field): string => $field[0].'='.rawurlencode($field[1]), $fields));

        $response = $this->http
            ->withToken($this->tokens->publisher())
            ->connectTimeout(2)
            ->timeout(5)
            ->withBody($body, 'application/x-www-form-urlencoded')
            ->post($this->hubUrl);

        if (! $response->successful()) {
            // Без тіла й заголовків: у журнал іде лише статус, задача повториться.
            throw new RuntimeException("Mercure publish failed with HTTP {$response->status()}.");
        }
    }
}
