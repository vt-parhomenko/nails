<?php

namespace App\Modules\Ai\Data;

/**
 * Один запит розпізнавання до однієї моделі (SttTranscriber): спільний для шлюзу (SttGateway, з обліком через
 * CostMeter) і бенчу (ai:stt-bench, ключ bench), щоб бенч міряв саме те тіло запиту, яке шле робота.
 *
 * provider — провайдер laravel/ai (openrouter, openrouter-bench, stub); language null — без language (автовизначення,
 * варіант бенчу); keyterms — уже обрізані під модель (SttTranscriber::keyterms()); options — user, session_id.
 */
final readonly class SttCall
{
    /**
     * @param  list<string>  $keyterms
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public string $audio,
        public string $mimeType,
        public string $model,
        public string $provider,
        public ?string $language,
        public array $keyterms = [],
        public array $options = [],
        public int $timeoutSeconds = 15,
    ) {}
}
