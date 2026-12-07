<?php

namespace App\Modules\Ai\Console;

use App\Modules\Ai\Actions\ForgetVoiceAudio;
use App\Modules\Ai\Support\VoiceAudio;
use App\Platform\Tenancy\TenantDb;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * ai:prune-voice-audio — щодня о 00:25 за Києвом (арх. 9.6; задача 1.5.3): аудіо голосових команд, чий строк
 * (voice_inputs.retention_until, ai_settings.audio_retention_days, типово 30 днів) минув і яке не позначене для
 * датасету. Кандидатів усіх тенантів дає SECURITY DEFINER-функція voice_audio_due() (лише ключі й шлях, арх. 5.3);
 * спершу видаляються файли з диска voice, потім рядки тенанта позначаються в його транзакції (ForgetVoiceAudio). Текст
 * розпізнавання лишається з ходом.
 */
final class PruneVoiceAudioCommand extends Command
{
    /** Кандидатів за один прохід; проходів — доки є кандидати, але не більше MAX_BATCHES. */
    private const int BATCH = 500;

    private const int MAX_BATCHES = 200;

    protected $signature = 'ai:prune-voice-audio';

    protected $description = 'Delete voice command audio past its retention date';

    public function handle(DatabaseManager $db, TenantDb $tenants, VoiceAudio $audio, ForgetVoiceAudio $forget): int
    {
        $now = CarbonImmutable::now();
        $deleted = 0;

        for ($batch = 0; $batch < self::MAX_BATCHES; $batch++) {
            $rows = $db->connection(TenantDb::CONNECTION)->select(
                'select tenant_id, id, audio_path from voice_audio_due(?::timestamptz, ?)',
                [$now->utc()->format('Y-m-d H:i:s.uP'), self::BATCH],
            );

            $byTenant = [];

            foreach ($rows as $row) {
                $audio->delete((string) $row->audio_path);
                $byTenant[(string) $row->tenant_id][] = (string) $row->id;
            }

            foreach ($byTenant as $tenantId => $ids) {
                $deleted += $tenants->run($tenantId, fn (Connection $connection): int => $forget->handle($connection, $ids, $now));
            }

            if (count($rows) < self::BATCH) {
                break;
            }
        }

        $this->info((string) __('ai.voice.pruned', ['count' => $deleted]));

        return self::SUCCESS;
    }
}
