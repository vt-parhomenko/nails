<?php

namespace App\Modules\Ai\Support;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Sleep;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Throwable;

/**
 * Повтори викликів OpenRouter (арх. 8.2): один повтор на помилку з'єднання (зокрема таймаут), 5xx або 429 з паузою
 * 0,5–1,5 с — лише якщо до межі ходу лишається не менше ai.retry.min_remaining_seconds після паузи. 400, 401, 402, 403,
 * 404 не повторюються ніколи (402 — алерт власнику робить шлюз).
 */
final class RetryPolicy
{
    public static function retryable(Throwable $exception): bool
    {
        if ($exception instanceof InvalidApiKeyException) {
            return false;
        }

        if ($exception instanceof ProviderConnectionException || $exception instanceof ProviderOverloadedException
            || $exception instanceof RateLimitedException || $exception instanceof ConnectionException) {
            return true;
        }

        if ($exception instanceof RequestException) {
            $status = $exception->response->status();

            return $status === 429 || $status >= 500;
        }

        return false;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $attempt
     * @param  float|null  $remainingSeconds  скільки лишилося до межі ходу (null — без межі)
     * @return T
     */
    public static function run(Closure $attempt, ?float $remainingSeconds = null): mixed
    {
        try {
            return $attempt();
        } catch (Throwable $exception) {
            if (! self::retryable($exception)) {
                throw $exception;
            }

            [$min, $max] = array_map('intval', (array) config('ai.retry.pause_ms', [500, 1500])) + [500, 1500];
            $pauseMs = random_int(min($min, $max), max($min, $max));

            if ($remainingSeconds !== null && $remainingSeconds - $pauseMs / 1000 < config()->integer('ai.retry.min_remaining_seconds', 5)) {
                throw $exception;
            }

            Sleep::for($pauseMs)->milliseconds();

            return $attempt();
        }
    }
}
