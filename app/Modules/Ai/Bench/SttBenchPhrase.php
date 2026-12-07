<?php

namespace App\Modules\Ai\Bench;

/**
 * Фраза набору бенчу STT (рядок phrases.jsonl, docs/stt-bench.md): аудіо (абсолютний шлях), MIME за розширенням,
 * тривалість (з файлу, з duration_ms рядка чи оцінка за розміром), еталонний текст і сутності з допустимими варіантами.
 */
final readonly class SttBenchPhrase
{
    /**
     * @param  list<array{type: string, text: string, accept: list<string>}>  $entities
     * @param  list<string>  $tags
     */
    public function __construct(
        public string $id,
        public string $audioPath,
        public string $mimeType,
        public int $durationMs,
        public string $text,
        public array $entities,
        public array $tags,
    ) {}
}
