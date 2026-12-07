<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Stub\StubScenarios;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * ai:stub-transcript — що «розпізнає» заглушка STT у dev без ключа (AI_DRIVER=stub, задача 1.5.3): будь-яке аудіо з
 * застосунку дасть цей текст, доки його не змінять чи не скинуть. Так Android проходить голосові сценарії, зокрема п'ять
 * фраз ТЗ (--phrase=schedule|free_slots|book|cancel_rebook|sick_day, а також undo — «верни як було» з resources/ai/stub-scenarios.json), без
 * перезапуску контейнерів. Текст лежить у кеші (redis-cache) і перекриває AI_STUB_TRANSCRIPT і сценарій. Лише local і
 * testing: на staging і продакшні заглушки немає.
 */
final class StubTranscriptCommand extends Command
{
    protected $signature = 'ai:stub-transcript
        {text? : Стенограма, яку поверне заглушка STT}
        {--phrase= : Фраза зі сценаріїв: schedule, free_slots, book, cancel_rebook, sick_day (ТЗ), undo}
        {--clear : Скинути: знову AI_STUB_TRANSCRIPT або сценарій}';

    protected $description = 'Choose what the dev speech recognition stub returns for any audio';

    public function handle(CacheFactory $cache): int
    {
        if (! app()->environment('local', 'testing')) {
            $this->error((string) __('ai.stub.local_only'));

            return self::FAILURE;
        }

        $store = $cache->store();
        $phrase = $this->option('phrase');
        $text = $this->argument('text');

        if ($this->option('clear')) {
            $store->forget(StubScenarios::CACHE_KEY);
        } elseif (is_string($phrase) && $phrase !== '') {
            $transcripts = StubScenarios::load()->transcripts;

            if (! isset($transcripts[$phrase])) {
                $this->error((string) __('ai.stub.unknown_phrase', ['phrase' => $phrase, 'phrases' => implode(', ', array_keys($transcripts))]));

                return self::FAILURE;
            }

            $store->forever(StubScenarios::CACHE_KEY, $transcripts[$phrase]);
        } elseif (is_string($text) && trim($text) !== '') {
            $store->forever(StubScenarios::CACHE_KEY, trim($text));
        }

        $scenarios = StubScenarios::load();
        $this->info((string) __('ai.stub.current', ['text' => $scenarios->transcript]));

        foreach ($scenarios->transcripts as $key => $transcript) {
            $this->line("  --phrase={$key}: {$transcript}");
        }

        return self::SUCCESS;
    }
}
