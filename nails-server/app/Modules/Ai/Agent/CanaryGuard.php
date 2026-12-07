<?php

namespace App\Modules\Ai\Agent;

use App\Modules\Ai\Guard\CanaryToken;

/**
 * Canary-токен одного ходу агента майстра (арх. 8.8.7; задача 1.5.8): інструмент перевіряє ним аргументи до виконання,
 * хід — відповідь моделі. Перше спрацювання запам'ятовується (де саме), і хід зупиняється перед наступним кроком
 * (AgentRequest::$cancelled): план відкидається, майстер бачить turn.failed security_blocked, власник системи — алерт.
 */
final class CanaryGuard
{
    private ?string $tripped = null;

    public function __construct(public readonly string $token) {}

    public static function forTenant(string $tenantId): self
    {
        return new self(CanaryToken::for($tenantId));
    }

    /** Порожній токен (тести інструментів без ходу): нічого не ловить. */
    public static function none(): self
    {
        return new self('');
    }

    /**
     * Перевірити значення; якщо в ньому токен — запам'ятати місце й повернути true.
     */
    public function inspect(mixed $value, string $where): bool
    {
        if ($this->token === '' || ! CanaryToken::leaks($this->token, $value)) {
            return false;
        }

        $this->tripped ??= $where;

        return true;
    }

    /** Де токен з'явився вперше (назва інструмента чи «answer»), або null. */
    public function tripped(): ?string
    {
        return $this->tripped;
    }
}
