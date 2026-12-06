<?php

namespace App\Modules\Billing\Exceptions;

use RuntimeException;

/**
 * Денний ліміт AI тенанта (або частка клієнтського агента в ньому, $clientAgentShare) вичерпано з урахуванням оцінки
 * виклику (арх. 8.9): голосовий агент відповідає «Денний ліміт AI вичерпано…», клієнтський — переходить у template_only.
 * Для API — 429 ai_daily_limit (арх. 7.11). Ліміт оновлюється опівночі за Києвом.
 */
final class DailyAiLimitExceeded extends RuntimeException
{
    public function __construct(public readonly string $tenantId, public readonly bool $clientAgentShare = false)
    {
        parent::__construct($clientAgentShare
            ? "Tenant [{$tenantId}] reached the client agent share of the daily AI limit."
            : "Tenant [{$tenantId}] reached the daily AI limit.");
    }
}
