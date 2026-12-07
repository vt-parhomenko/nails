<?php

namespace App\Modules\Ai\Support;

use App\Modules\Ai\Events\OpenRouterCreditsExhausted;
use App\Modules\Ai\Exceptions\AiUnavailable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\RequestException;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Throwable;

/**
 * Помилки SDK і HTTP → AiUnavailable з причиною (арх. 8.2). 402 (баланс OpenRouter чи ліміт ключа) — алерт власнику
 * системи, не частіше разу на годину. Помилки нашого обліку (кредити, денний ліміт, каталог) і ланцюжка — як є.
 */
final readonly class ProviderErrors
{
    public function __construct(private Cache $cache, private Dispatcher $events) {}

    public function translate(Throwable $exception): ?AiUnavailable
    {
        return match (true) {
            $exception instanceof AiUnavailable => $exception,
            $exception instanceof InsufficientCreditsException => $this->providerCredits($exception),
            $exception instanceof InvalidApiKeyException => new AiUnavailable(AiUnavailable::NOT_CONFIGURED, 'OpenRouter rejected the API key (401).', $exception),
            RetryPolicy::retryable($exception) => new AiUnavailable(AiUnavailable::UNAVAILABLE, 'OpenRouter is unavailable: '.self::summary($exception), $exception),
            $exception instanceof RequestException => new AiUnavailable(AiUnavailable::REJECTED, 'OpenRouter rejected the request: '.self::summary($exception), $exception),
            $exception instanceof AiException => new AiUnavailable(AiUnavailable::UNAVAILABLE, 'OpenRouter returned an error: '.mb_substr($exception->getMessage(), 0, 300), $exception),
            default => null,
        };
    }

    private function providerCredits(Throwable $exception): AiUnavailable
    {
        $key = config()->string('ai.openrouter.key_name', 'prod');

        if ($this->cache->add("ai:openrouter-402:{$key}", true, 3600)) {
            $this->events->dispatch(new OpenRouterCreditsExhausted($key));
        }

        return new AiUnavailable(AiUnavailable::PROVIDER_CREDITS, 'OpenRouter credits or the key limit are exhausted (402).', $exception);
    }

    private static function summary(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            $message = $exception->response->json('error.message');

            return "HTTP {$exception->response->status()}".(is_string($message) ? ' '.mb_substr($message, 0, 200) : '');
        }

        $previous = $exception->getPrevious();

        return $previous instanceof RequestException ? self::summary($previous) : mb_substr($exception->getMessage(), 0, 200);
    }
}
