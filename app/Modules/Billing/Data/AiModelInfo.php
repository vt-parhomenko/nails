<?php

namespace App\Modules\Billing\Data;

use App\Modules\Billing\Enums\AiModelKind;

/**
 * Модель каталогу OpenRouter (рядок ai_models, арх. 4.1, 8.2). Ціни — точні десяткові рядки в доларах за одиницю: за
 * токен (prompt, completion, cache_read), за запит, за секунду аудіо (STT). ZDR-ендпоінти — провайдер, тег, ціни й
 * supported_parameters кожного: з них 1.5.2 будує параметри запиту (RequestParams).
 */
final readonly class AiModelInfo
{
    /**
     * @param  array<string, mixed>  $pricing  сирий об'єкт pricing з /models (зокрема overrides)
     * @param  list<string>  $supportedParameters
     * @param  list<array{provider: string, tag: string, supported_parameters: list<string>, price_prompt: ?string, price_completion: ?string, context_length: ?int}>  $zdrEndpoints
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
}
