<?php

namespace App\Modules\Ai\Data;

use App\Modules\Ai\Enums\AiRole;

/**
 * Що саме надсилає роль (RequestParams, арх. 8.2): ланцюжок models[], можливості моделі, які використовує запит
 * ($parameters — назви з supported_parameters каталогу), обмеження виходу і поля OpenRouter (provider, user, session_id).
 * Кожна модель ланцюжка має доступний ZDR-ендпоінт з усіма $parameters — тому require_parameters: true безпечний.
 */
final readonly class RequestPlan
{
    /**
     * @param  list<string>  $models
     * @param  list<string>  $parameters
     * @param  array<string, string>  $maxPrice
     */
    public function __construct(
        public AiRole $role,
        public array $models,
        public array $parameters,
        public string $tokenParameter,
        public int $maxTokens,
        public ?string $reasoningEffort,
        public ?int $seed,
        public array $maxPrice,
    ) {}

    public function sends(string $parameter): bool
    {
        return in_array($parameter, $this->parameters, true);
    }

    /**
     * Поля тіла запиту понад ті, що додає SDK (messages, tools, tool_choice, response_format; max_tokens — через
     * maxTokens() агента): models[], provider, user (HMAC тенанта), session_id і можливості з плану.
     *
     * @return array<string, mixed>
     */
    public function body(string $userHash, ?string $sessionId): array
    {
        $body = [
            'models' => $this->models,
            'provider' => [
                'zdr' => true,
                'data_collection' => 'deny',
                'require_parameters' => true,
                'allow_fallbacks' => true,
                'max_price' => $this->maxPrice,
            ],
            'user' => $userHash,
        ];

        if ($sessionId !== null) {
            $body['session_id'] = $sessionId;
        }

        if ($this->tokenParameter === 'max_completion_tokens') {
            $body['max_completion_tokens'] = $this->maxTokens;
        }

        if ($this->reasoningEffort !== null && $this->sends('reasoning')) {
            $body['reasoning'] = ['effort' => $this->reasoningEffort];
        }

        if ($this->seed !== null && $this->sends('seed')) {
            $body['seed'] = $this->seed;
        }

        return $body;
    }
}
