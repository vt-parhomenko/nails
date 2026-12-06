<?php

namespace App\Modules\Ai\Actions;

use App\Modules\Ai\Enums\OpenRouterKey;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use stdClass;

/**
 * Знімок накопиченої витрати ключа OpenRouter (ai_key_usage_snapshots) і різниця з попереднім (арх. 8.2). Різниця —
 * витрата між знімками; ключ замінили (накопичене зменшилося) — уся нова накопичена сума. Перший знімок — null.
 */
final class RecordKeyUsageSnapshot
{
    /**
     * @return array{delta: int|null, since: CarbonImmutable|null}
     */
    public function handle(Connection $db, OpenRouterKey $key, int $usageMicros, CarbonImmutable $now): array
    {
        $previous = $db->table('ai_key_usage_snapshots')->where('key', $key->value)->orderByDesc('observed_at')->first(['usage_micros', 'observed_at']);

        $db->table('ai_key_usage_snapshots')->insert([
            'key' => $key->value,
            'usage_micros' => $usageMicros,
            'observed_at' => $now->utc()->format('Y-m-d H:i:s.uP'),
        ]);

        if (! $previous instanceof stdClass) {
            return ['delta' => null, 'since' => null];
        }

        $before = (int) $previous->usage_micros;

        return [
            'delta' => $usageMicros >= $before ? $usageMicros - $before : $usageMicros,
            'since' => CarbonImmutable::parse((string) $previous->observed_at),
        ];
    }
}
