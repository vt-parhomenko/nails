<?php

namespace App\Modules\Ai\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * OpenRouter відповів 402 — баланс акаунта чи ліміт ключа вичерпано (арх. 8.2): негайний алерт власнику системи
 * (не частіше разу на годину на ключ).
 */
final readonly class OpenRouterCreditsExhausted implements ShouldDispatchAfterCommit
{
    public function __construct(public string $key) {}
}
