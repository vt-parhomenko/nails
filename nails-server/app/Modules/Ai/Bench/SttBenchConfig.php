<?php

namespace App\Modules\Ai\Bench;

/**
 * Варіант бенчу STT (арх. 8.10, план 1.5.4): модель × розмір словника × з language чи без (автовизначення).
 * keyterms — уже обрізані так, як їх надішле запит (SttTranscriber::keyterms()), requestedKeyterms — розмір, який просили.
 */
final readonly class SttBenchConfig
{
    /**
     * @param  list<string>  $keyterms
     */
    public function __construct(
        public string $model,
        public int $requestedKeyterms,
        public array $keyterms,
        public ?string $language,
    ) {}

    public function label(): string
    {
        return sprintf('%s · keyterms %d · %s', $this->model, count($this->keyterms), $this->language ?? 'auto');
    }
}
