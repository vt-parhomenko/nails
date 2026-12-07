<?php

namespace App\Modules\Ai\Support;

use Laravel\Ai\Attributes\CacheInstructions;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasMiddleware;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * Агент laravel/ai, яким шлюз виконує хід (арх. 8.2): інструкції, інструменти, middleware кроку (бюджет, облік),
 * поля OpenRouter у тілі (models[], provider, user, session_id, reasoning, seed) і обмеження кроків та виходу. Новий на
 * кожен хід (арх. 3.2, правило 6). #[Temperature] і temperature не задаються (арх. 8.2).
 */
#[CacheInstructions]
class GatewayAgent implements Agent, HasMiddleware, HasProviderOptions, HasTools
{
    use Promptable;

    /**
     * @param  list<ToolAdapter>  $tools
     * @param  list<object>  $middleware
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        private readonly string $instructions,
        private readonly array $tools,
        private readonly array $middleware,
        private readonly array $body,
        private readonly ?int $maxTokens,
        private readonly int $maxSteps,
    ) {}

    public function instructions(): Stringable|string
    {
        return $this->instructions;
    }

    public function tools(): iterable
    {
        return $this->tools;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return $this->middleware;
    }

    public function providerOptions(Lab|string $provider): array
    {
        return $this->body;
    }

    public function maxTokens(): ?int
    {
        return $this->maxTokens;
    }

    public function maxSteps(): int
    {
        return $this->maxSteps;
    }
}
