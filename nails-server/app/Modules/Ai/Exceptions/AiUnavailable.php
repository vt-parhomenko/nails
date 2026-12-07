<?php

namespace App\Modules\Ai\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Виклик LLM не вдався з причин поза тенантом (арх. 8.2): OpenRouter недоступний після повтору (unavailable), відхилив
 * запит (rejected: 400/403/404), ключ недійсний чи не заданий (not_configured), баланс OpenRouter вичерпано
 * (provider_credits: 402 — алерт власнику). Хід агента майстра не перезапускається (tries = 1): майстер повторює сам.
 */
final class AiUnavailable extends RuntimeException
{
    public const string UNAVAILABLE = 'unavailable';

    public const string REJECTED = 'rejected';

    public const string NOT_CONFIGURED = 'not_configured';

    public const string PROVIDER_CREDITS = 'provider_credits';

    public function __construct(public readonly string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
