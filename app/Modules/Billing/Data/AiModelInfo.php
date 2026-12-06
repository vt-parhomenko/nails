<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AiModelKind;

/**
 * Модель каталогу OpenRouter (рядок ai_models, арх. 4.1, 8.2). Ціни — точні десяткові рядки в доларах за одиницю: за
 * токен (prompt, completion, cache_read), за запит, за секунду аудіо (STT). ZDR-ендпоінти — провайдер, тег, ціни й
 * supported_parameters кожного: з них 1.5.2 будує параметри запиту (RequestParams). safety_retention — ендпоінт може
 * зберігати запити, які позначили класифікатори провайдера: з налаштуванням акаунта «лише ZDR» він недоступний (арх. 8.2);
 * немає поля (каталог до 1.5.2) — вважаємо, що так.
 */
final readonly class AiModelInfo
{
    /**
     * @param  array<string, mixed>  $pricing  сирий об'єкт pricing з /models (зокрема overrides)
     * @param  list<string>  $supportedParameters
     * @param  list<array{provider: string, tag: string, supported_parameters: list<string>, price_prompt: ?string, price_completion: ?string, context_length: ?int, safety_retention?: bool}>  $zdrEndpoints
     */
    public function __construct(
        public string $modelId,
        public AiModelKind $kind,
        public string $name,
        public ?string $pricePrompt,
        public ?string $priceCompletion,
        public ?string $priceRequest,
        public ?string $priceCacheRead,
        public ?string $priceAudioSecond,
        public array $pricing,
        public ?int $contextLength,
        public array $supportedParameters,
        public array $zdrEndpoints,
    ) {}

    public function zdr(): bool
    {
        return $this->zdrEndpoints !== [];
    }

    /**
     * ZDR-ендпоінти, на які реально може піти запит: без Safety Retention, якщо акаунт OpenRouter у режимі «лише ZDR».
     *
     * @return list<array{provider: string, tag: string, supported_parameters: list<string>, price_prompt: ?string, price_completion: ?string, context_length: ?int, safety_retention?: bool}>
     */
    public function routableEndpoints(bool $allowSafetyRetention): array
    {
        return array_values(array_filter(
            $this->zdrEndpoints,
            fn (array $endpoint): bool => $allowSafetyRetention || ($endpoint['safety_retention'] ?? true) === false,
        ));
    }
}
