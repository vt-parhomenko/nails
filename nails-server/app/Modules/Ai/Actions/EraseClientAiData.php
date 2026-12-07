<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Support\VoiceAudio;
use App\Platform\Support\Casts\PostgresTextArray;
use Illuminate\Database\Connection;

/**
 * ПД клієнта в AI-таблицях (client:erase, арх. 9.6, 15.2): ходи агента, їхні кроки й сирі запити, голосові входи з
 * аудіо, плани й пункти, правки майстра, де модель чи майстер бачили цю клієнтку (scrub_client_ai_data(), міграція
 * 2026_12_16_100000). Викликає EraseClient у своїй транзакції тенанта, до знеособлення клієнта: ім'я, телефон і
 * розмовні назви функція бере з його рядка. Файли аудіо видаляються після коміту; відкат лишає їх на місці.
 */
final readonly class EraseClientAiData
{
    public function __construct(private VoiceAudio $audio) {}

    /**
     * @param  list<string>  $clientIds  клієнтка і склеєні з нею
     * @param  string  $marker  чим замінити ім'я й телефон у пунктах планів
     * @return int скільки ходів знеособлено
     */
    public function handle(Connection $db, array $clientIds, string $marker): int
    {
        $turns = 0;
        $paths = [];

        foreach ($clientIds as $clientId) {
            $row = $db->selectOne('select turns, audio_paths from scrub_client_ai_data(?::uuid, ?)', [$clientId, $marker]);
            $turns += (int) $row->turns;
            $paths = [...$paths, ...PostgresTextArray::parse((string) $row->audio_paths)];
        }

        if ($paths !== []) {
            $db->afterCommit(function () use ($paths): void {
                foreach ($paths as $path) {
                    $this->audio->delete($path);
                }
            });
        }

        return $turns;
    }
}
