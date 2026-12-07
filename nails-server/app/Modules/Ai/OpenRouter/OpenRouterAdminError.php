<?php

namespace App\Modules\Ai\OpenRouter;

use RuntimeException;

/**
 * Запит AdminClient не вдався: ключ не задано, OpenRouter недоступний чи відповів не так, як описано в документації.
 */
final class OpenRouterAdminError extends RuntimeException
{
    public function __construct(public readonly string $path, public readonly int $status, string $reason)
    {
        parent::__construct("OpenRouter {$path}: {$reason}");
    }
}
